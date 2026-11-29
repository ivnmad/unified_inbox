<?php

/**
 * Unified Inbox - Thunderbird-style multi-account inbox for Roundcube.
 *
 * Independent Roundcube plugin working alongside Gecka ident_switch without
 * modifying Gecka tables or Roundcube core files.
 *
 * @version 0.2.2
 * @license GPL-3.0-or-later
 */
require_once __DIR__ . '/lib/UnifiedInboxAccountProvider.php';
require_once __DIR__ . '/lib/UnifiedInboxCache.php';
require_once __DIR__ . '/lib/UnifiedInboxImapReader.php';
require_once __DIR__ . '/lib/UnifiedInboxMailer.php';

class unified_inbox extends rcube_plugin
{
    public $task = 'mail|settings';

    private const UNIFIED_FOLDERS = [
        'inbox'   => ['label' => 'folder_inbox',   'icon' => 'inbox'],
        'unread'  => ['label' => 'folder_unread',  'icon' => 'collection unread'],
        'flagged' => ['label' => 'folder_flagged', 'icon' => 'flagged'],
        'sent'    => ['label' => 'folder_sent',    'icon' => 'sent'],
        'trash'   => ['label' => 'folder_trash',   'icon' => 'trash'],
    ];

    public function init()
    {
        $this->load_config();
        $this->add_texts('localization/', true);

        $skin_path = $this->local_skin_path();
        if (file_exists(__DIR__ . '/' . $skin_path . '/unified_inbox.css')) {
            $this->include_stylesheet($skin_path . '/unified_inbox.css');
        } else {
            $this->include_stylesheet('skins/elastic/unified_inbox.css');
        }

        $this->register_action('plugin.unified_inbox', [$this, 'action']);
        $this->register_action('plugin.unified_inbox_message', [$this, 'message_action']);
        $this->register_action('plugin.unified_inbox_op', [$this, 'message_operation_action']);
        $this->register_action('plugin.unified_inbox_reply', [$this, 'reply_action']);
        $this->register_action('plugin.unified_inbox_prefs', [$this, 'preferences_action']);
        $this->register_action('plugin.unified_inbox_save', [$this, 'save_preferences']);

        $this->add_hook('render_page', [$this, 'integrate_gecka_switcher']);
        if (rcmail::get_instance()->task === 'settings') {
            $this->add_hook('settings_actions', [$this, 'settings_actions']);
        }
    }

    /** Add Unified Inbox to Gecka ident_switch 5.x selector across all mail task views. */
    public function integrate_gecka_switcher($args)
    {
        if (rcmail::get_instance()->task === 'mail') {
            $this->include_script('skins/elastic/unified_inbox.js');
        }
        return $args;
    }

    /** Add a native Roundcube Settings navigation entry. */
    public function settings_actions($args)
    {
        $args['actions'][] = [
            'action' => 'plugin.unified_inbox_prefs',
            'class'  => 'unified-inbox',
            'label'  => 'settings',
            'title'  => 'settings',
            'domain' => 'unified_inbox',
        ];
        return $args;
    }

    public function action()
    {
        $this->send_plugin_page('Unified Inbox', true);
    }

    public function preferences_action()
    {
        $this->send_plugin_page($this->gettext('settings'), false);
    }

    public function message_action()
    {
        $this->send_plugin_page('Unified Inbox', true);
    }

    /** Phase 4: Reply / Reply All using the originating account identity and SMTP server. */
    public function reply_action()
    {
        $rc = rcmail::get_instance();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!$rc->check_request()) {
                $rc->output->show_message('invalidrequest', 'error');
                $rc->output->redirect(['_task' => 'mail', '_action' => 'plugin.unified_inbox']);
                return;
            }

            $accounts = (new UnifiedInboxAccountProvider($rc))->get_accounts();
            $selected = $this->selected_accounts($accounts);
            $account_key = (string) rcube_utils::get_input_value('_account', rcube_utils::INPUT_POST);
            $uid = (int) rcube_utils::get_input_value('_uid', rcube_utils::INPUT_POST);
            $mbox = trim((string) rcube_utils::get_input_value('_mbox', rcube_utils::INPUT_POST)) ?: 'INBOX';
            $folder = $this->normalize_unified_folder((string) rcube_utils::get_input_value('_folder', rcube_utils::INPUT_POST));
            $page = max(1, (int) rcube_utils::get_input_value('_page', rcube_utils::INPUT_POST));

            $account = $this->find_selected_account($accounts, $selected, $account_key);
            if (!$account) {
                $rc->output->show_message($this->gettext('account_unavailable'), 'error');
                $rc->output->redirect(['_task' => 'mail', '_action' => 'plugin.unified_inbox', '_folder' => $folder, '_page' => $page]);
                return;
            }

            try {
                $mailer = new UnifiedInboxMailer($rc, $account);
                $mailer->send_reply([
                    'to'          => (string) rcube_utils::get_input_value('_to', rcube_utils::INPUT_POST),
                    'cc'          => (string) rcube_utils::get_input_value('_cc', rcube_utils::INPUT_POST),
                    'subject'     => (string) rcube_utils::get_input_value('_subject', rcube_utils::INPUT_POST),
                    'body'        => (string) rcube_utils::get_input_value('_body', rcube_utils::INPUT_POST),
                    'in_reply_to' => (string) rcube_utils::get_input_value('_in_reply_to', rcube_utils::INPUT_POST),
                    'references'  => (string) rcube_utils::get_input_value('_references', rcube_utils::INPUT_POST),
                ]);

                $this->cache()->invalidate_account($account_key);
                $rc->output->show_message($this->gettext('reply_sent'), 'confirmation');
                $rc->output->redirect([
                    '_task'    => 'mail',
                    '_action'  => 'plugin.unified_inbox',
                    '_folder'  => $folder,
                    '_page'    => $page,
                    '_account' => $account_key,
                    '_mbox'    => $mbox,
                    '_uid'     => $uid,
                ]);
                return;
            } catch (Throwable $e) {
                rcube::raise_error([
                    'code' => 500, 'type' => 'php', 'file' => __FILE__, 'line' => __LINE__,
                    'message' => 'Unified Inbox reply failed: ' . $e->getMessage(),
                ], true, false);
                $rc->output->show_message($e->getMessage(), 'error');
            }
        }

        $this->send_plugin_page('Unified Inbox - Reply', true);
    }

    /** Phase 3: Execute mark read/unread, flag/unflag, move, or delete on originating IMAP server. */
    public function message_operation_action()
    {
        $rc = rcmail::get_instance();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$rc->check_request()) {
            $rc->output->show_message('invalidrequest', 'error');
            $rc->output->redirect(['_task' => 'mail', '_action' => 'plugin.unified_inbox']);
            return;
        }

        $accounts = (new UnifiedInboxAccountProvider($rc))->get_accounts();
        $selected = $this->selected_accounts($accounts);
        $account_key = (string) rcube_utils::get_input_value('_account', rcube_utils::INPUT_POST);
        $uid = (int) rcube_utils::get_input_value('_uid', rcube_utils::INPUT_POST);
        $mailbox = trim((string) rcube_utils::get_input_value('_mbox', rcube_utils::INPUT_POST)) ?: 'INBOX';
        $folder = $this->normalize_unified_folder((string) rcube_utils::get_input_value('_folder', rcube_utils::INPUT_POST));
        $op = (string) rcube_utils::get_input_value('_op', rcube_utils::INPUT_POST);
        $target_mbox = trim((string) rcube_utils::get_input_value('_target_mbox', rcube_utils::INPUT_POST));
        $page = max(1, (int) rcube_utils::get_input_value('_page', rcube_utils::INPUT_POST));
        $filter_account = (string) rcube_utils::get_input_value('_filter_account', rcube_utils::INPUT_POST);

        $account = $this->find_selected_account($accounts, $selected, $account_key);
        if (!$account || $uid < 1) {
            $rc->output->show_message($this->gettext('message_unavailable'), 'error');
            $rc->output->redirect(['_task' => 'mail', '_action' => 'plugin.unified_inbox', '_folder' => $folder, '_page' => $page]);
            return;
        }

        $keep_selection = true;
        try {
            $reader = new UnifiedInboxImapReader($rc, $account);
            switch ($op) {
                case 'mark_read':
                    $reader->set_message_flag($uid, $mailbox, 'SEEN', true);
                    $rc->output->show_message($this->gettext('marked_read'), 'confirmation');
                    break;
                case 'mark_unread':
                    $reader->set_message_flag($uid, $mailbox, 'SEEN', false);
                    $rc->output->show_message($this->gettext('marked_unread'), 'confirmation');
                    break;
                case 'flag':
                    $reader->set_message_flag($uid, $mailbox, 'FLAGGED', true);
                    $rc->output->show_message($this->gettext('flagged'), 'confirmation');
                    break;
                case 'unflag':
                    $reader->set_message_flag($uid, $mailbox, 'FLAGGED', false);
                    $rc->output->show_message($this->gettext('unflagged'), 'confirmation');
                    break;
                case 'move':
                    if ($target_mbox === '') {
                        throw new InvalidArgumentException('Target folder is required.');
                    }
                    $reader->move_message($uid, $mailbox, $target_mbox);
                    $keep_selection = false;
                    $rc->output->show_message($this->gettext('moved_ok'), 'confirmation');
                    break;
                case 'delete':
                    $reader->delete_message($uid, $mailbox);
                    $keep_selection = false;
                    $rc->output->show_message($this->gettext('deleted_ok'), 'confirmation');
                    break;
                default:
                    throw new InvalidArgumentException('Unsupported operation.');
            }

            $this->cache()->invalidate_account($account_key);
        } catch (Throwable $e) {
            rcube::raise_error([
                'code' => 500, 'type' => 'php', 'file' => __FILE__, 'line' => __LINE__,
                'message' => 'Unified Inbox operation failed: ' . $e->getMessage(),
            ], true, false);
            $rc->output->show_message($e->getMessage(), 'error');
        }

        $redirect = [
            '_task'   => 'mail',
            '_action' => 'plugin.unified_inbox',
            '_folder' => $folder,
            '_page'   => $page,
        ];
        if ($filter_account !== '') {
            $redirect['_filter_account'] = $filter_account;
        }
        if ($keep_selection) {
            $redirect['_account'] = $account_key;
            $redirect['_mbox'] = $mailbox;
            $redirect['_uid'] = $uid;
        }
        $rc->output->redirect($redirect);
    }

    private function send_plugin_page(string $title, bool $use_elastic_shell): void
    {
        $rc = rcmail::get_instance();
        $this->register_handler('plugin.unified_inbox_body', [$this, 'page_body']);
        $this->register_handler('plugin.body', [$this, 'page_body']);
        $rc->output->set_pagetitle($title);

        if ($use_elastic_shell && $this->has_elastic_template($rc)) {
            $rc->output->send('unified_inbox.unified_inbox');
            return;
        }
        $rc->output->send('plugin');
    }

    private function has_elastic_template(rcmail $rc): bool
    {
        $skin = (string) $rc->config->get('skin', 'elastic');
        if (file_exists(__DIR__ . '/skins/' . $skin . '/templates/unified_inbox.html')) {
            return true;
        }
        $extends = (array) ($rc->output->get_env('skin_extends') ?? []);
        foreach ($extends as $parent_skin) {
            if (file_exists(__DIR__ . '/skins/' . $parent_skin . '/templates/unified_inbox.html')) {
                return true;
            }
        }
        return file_exists(__DIR__ . '/skins/elastic/templates/unified_inbox.html')
            && stripos($skin, 'elastic') !== false;
    }

    /** Save selected account keys to this Roundcube user's preferences. */
    public function save_preferences()
    {
        $rc = rcmail::get_instance();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$rc->check_request()) {
            $rc->output->show_message('invalidrequest', 'error');
            $rc->output->redirect(['_task' => 'settings', '_action' => 'plugin.unified_inbox_prefs']);
            return;
        }

        $accounts = (new UnifiedInboxAccountProvider($rc))->get_accounts();
        $valid = [];
        foreach ($accounts as $account) {
            $valid[$account['key']] = true;
        }

        $posted = rcube_utils::get_input_value('_accounts', rcube_utils::INPUT_POST);
        $selected = [];
        if (is_array($posted)) {
            foreach ($posted as $key) {
                $key = (string) $key;
                if (isset($valid[$key])) {
                    $selected[] = $key;
                }
            }
        }

        $prefs = $rc->user->get_prefs();
        $prefs['unified_inbox_accounts'] = array_values(array_unique($selected));
        $rc->user->save_prefs($prefs);
        $this->cache()->invalidate_all();

        $return_to = rcube_utils::get_input_value('_return', rcube_utils::INPUT_POST);
        if ($return_to === 'settings') {
            $rc->output->redirect(['_task' => 'settings', '_action' => 'plugin.unified_inbox_prefs']);
            return;
        }
        $rc->output->redirect(['_task' => 'mail', '_action' => 'plugin.unified_inbox']);
    }

    /** Roundcube built-in plugin template content handler. */
    public function page_body($attrib = [])
    {
        $rc = rcmail::get_instance();
        if ($rc->task === 'settings' || $rc->action === 'plugin.unified_inbox_prefs') {
            return $this->render_preferences();
        }
        return $this->render_mail_workspace($rc->action === 'plugin.unified_inbox_reply');
    }

    private function cache(): UnifiedInboxCache
    {
        $ttl = (int) rcmail::get_instance()->config->get('unified_inbox_cache_ttl', 60);
        return new UnifiedInboxCache($ttl);
    }

    private function normalize_unified_folder(string $folder): string
    {
        $key = strtolower(trim($folder));
        return isset(self::UNIFIED_FOLDERS[$key]) ? $key : 'inbox';
    }

    private function selected_accounts(array $accounts): array
    {
        $prefs = rcmail::get_instance()->user->get_prefs();
        $saved = $prefs['unified_inbox_accounts'] ?? null;
        if (!is_array($saved)) {
            $saved = array_column($accounts, 'key');
        }
        return array_values(array_intersect($saved, array_column($accounts, 'key')));
    }

    private function find_selected_account(array $accounts, array $selected, string $account_key): ?array
    {
        if ($account_key === '' || !in_array($account_key, $selected, true)) {
            return null;
        }
        foreach ($accounts as $account) {
            if ($account['key'] === $account_key) {
                return $account;
            }
        }
        return null;
    }

    private function render_preferences(): string
    {
        $rc = rcmail::get_instance();
        $accounts = (new UnifiedInboxAccountProvider($rc))->get_accounts();
        $selected = $this->selected_accounts($accounts);

        $html = '<div id="unified-inbox" class="boxcontent">';
        $html .= '<h2>' . rcube::Q($this->gettext('settings')) . '</h2>';
        $html .= '<p class="hint">' . rcube::Q($this->gettext('settings_intro')) . '</p>';

        if (!$accounts) {
            $html .= '<p class="ui-alert">' . rcube::Q($this->gettext('no_accounts')) . '</p>';
        } else {
            $html .= '<form method="post" action="./?_task=settings&amp;_action=plugin.unified_inbox_save">';
            $html .= '<input type="hidden" name="_token" value="' . rcube::Q($rc->get_request_token()) . '">';
            $html .= '<input type="hidden" name="_return" value="settings">';
            $html .= '<div class="unified-toolbar-actions">';
            $html .= '<button type="button" class="btn btn-secondary btn-sm button" id="unified-select-all">' . rcube::Q($this->gettext('select_all')) . '</button> ';
            $html .= '<button type="button" class="btn btn-secondary btn-sm button" id="unified-select-none">' . rcube::Q($this->gettext('deselect_all')) . '</button>';
            $html .= '</div>';
            $html .= '<div class="unified-account-list">';
            foreach ($accounts as $account) {
                $checked = in_array($account['key'], $selected, true) ? ' checked="checked"' : '';
                $html .= '<label><input type="checkbox" name="_accounts[]" value="' . rcube::Q($account['key']) . '"' . $checked . '> '
                    . '<strong>' . rcube::Q($account['label']) . '</strong> '
                    . '<span class="hint">(' . rcube::Q($account['email']) . ' — ' . rcube::Q($account['host']) . ':' . (int) $account['port'] . ')</span></label>';
            }
            $html .= '</div>';
            $html .= '<p><button type="submit" class="btn btn-primary button mainaction">' . rcube::Q($this->gettext('save_selection')) . '</button> ';
            $html .= '<a class="btn btn-secondary button" href="./?_task=mail&amp;_action=plugin.unified_inbox">' . rcube::Q($this->gettext('open_unified_inbox')) . '</a></p>';
            $html .= '</form>';
        }

        $html .= '</div>';
        return $html;
    }

    /**
     * Render the integrated Roundcube Elastic 3-column mail layout:
     * #layout-sidebar (Gecka switcher + Unified Folders + account filter)
     * #layout-list (search + Elastic message listing + pagination)
     * #layout-content (Elastic toolbar + message reader or reply composer)
     */
    private function render_mail_workspace(bool $is_reply_view = false): string
    {
        $rc = rcmail::get_instance();
        $accounts = (new UnifiedInboxAccountProvider($rc))->get_accounts();
        $selected = $this->selected_accounts($accounts);

        $folder = $this->normalize_unified_folder((string) rcube_utils::get_input_value('_folder', rcube_utils::INPUT_GET));
        $page = max(1, (int) rcube_utils::get_input_value('_page', rcube_utils::INPUT_GET));
        $selected_account_key = (string) rcube_utils::get_input_value('_account', rcube_utils::INPUT_GET);
        $selected_mbox = trim((string) rcube_utils::get_input_value('_mbox', rcube_utils::INPUT_GET)) ?: 'INBOX';
        $selected_uid = (int) rcube_utils::get_input_value('_uid', rcube_utils::INPUT_GET);
        $load_images = (int) rcube_utils::get_input_value('_load_images', rcube_utils::INPUT_GET) === 1;
        $filter_account = (string) rcube_utils::get_input_value('_filter_account', rcube_utils::INPUT_GET);
        $search_query = trim((string) rcube_utils::get_input_value('_q', rcube_utils::INPUT_GET));
        $force_refresh = (int) rcube_utils::get_input_value('_refresh', rcube_utils::INPUT_GET) === 1;
        $reply_all = (int) rcube_utils::get_input_value('_all', rcube_utils::INPUT_GET) === 1;

        $per_page = max(10, min(100, (int) $rc->config->get('unified_inbox_per_page', 50)));
        $fetch_limit = ($page * $per_page) + $per_page;
        $cache = $this->cache();
        if ($force_refresh) {
            $cache->invalidate_all();
        }

        $messages = [];
        $errors = [];
        $account_by_key = [];

        foreach ($accounts as $account) {
            $account_by_key[$account['key']] = $account;
            if (!in_array($account['key'], $selected, true)) {
                continue;
            }
            if ($filter_account !== '' && $filter_account !== $account['key']) {
                continue;
            }

            try {
                $cached = $force_refresh ? null : $cache->get($account['key'], $folder, $fetch_limit);
                if (is_array($cached)) {
                    $account_messages = $cached;
                } else {
                    $reader = new UnifiedInboxImapReader($rc, $account);
                    $account_messages = $reader->latest_headers($fetch_limit, $folder);
                    $cache->set($account['key'], $folder, $fetch_limit, $account_messages);
                }
                $messages = array_merge($messages, $account_messages);
            } catch (Throwable $e) {
                $errors[] = $account['label'] . ': ' . $this->gettext('account_unavailable');
                rcube::raise_error([
                    'code' => 500, 'type' => 'php', 'file' => __FILE__, 'line' => __LINE__,
                    'message' => 'Unified Inbox account read failed: ' . $e->getMessage(),
                ], true, false);
            }
        }

        if ($search_query !== '') {
            $needle = function_exists('mb_strtolower') ? mb_strtolower($search_query) : strtolower($search_query);
            $messages = array_values(array_filter($messages, static function (array $m) use ($needle): bool {
                $hay = ($m['subject'] ?? '') . ' ' . ($m['from'] ?? '') . ' ' . ($m['account'] ?? '');
                $lower = function_exists('mb_strtolower') ? mb_strtolower($hay) : strtolower($hay);
                return strpos($lower, $needle) !== false;
            }));
        }

        usort($messages, static function ($a, $b) {
            return $b['timestamp'] <=> $a['timestamp'];
        });

        // Compute unread counts per virtual folder across selected accounts.
        $folder_unread_count = 0;
        foreach ($messages as $m) {
            if (empty($m['seen'])) {
                $folder_unread_count++;
            }
        }

        $total_loaded = count($messages);
        $messages = array_slice($messages, ($page - 1) * $per_page, $per_page);

        $selected_message = null;
        if ($selected_uid > 0 && isset($account_by_key[$selected_account_key])
            && in_array($selected_account_key, $selected, true)) {
            foreach ($messages as $candidate) {
                if ($candidate['account_key'] === $selected_account_key
                    && (int) $candidate['uid'] === $selected_uid
                    && $candidate['folder'] === $selected_mbox) {
                    $selected_message = $candidate;
                    break;
                }
            }
            if (!$selected_message) {
                $selected_message = ['account_key' => $selected_account_key, 'uid' => $selected_uid, 'folder' => $selected_mbox];
            }
        }

        $filter_qs = '&amp;_folder=' . rawurlencode($folder)
            . ($filter_account !== '' ? '&amp;_filter_account=' . rawurlencode($filter_account) : '')
            . ($search_query !== '' ? '&amp;_q=' . rawurlencode($search_query) : '');

        $folder_title = $this->gettext(self::UNIFIED_FOLDERS[$folder]['label']);

        // 1. Left Sidebar (#layout-sidebar) matching Elastic's mail.html
        $html = '<div id="layout-sidebar" class="listbox unified-elastic-sidebar" role="navigation" aria-label="Unified folders">';
        $html .= '<div class="header">';
        $html .= '<a class="button icon back-list-button" href="#back"><span class="inner">Back</span></a>';
        // Gecka ident_switch locates .header-title.username in Elastic and replaces it with #ident-switch-wrapper.
        $html .= '<span class="header-title username">' . rcube::Q($rc->user->get_username()) . '</span>';
        $html .= '<a class="button icon settings sidebar-menu" href="./?_task=settings&amp;_action=plugin.unified_inbox_prefs" title="' . rcube::Q($this->gettext('choose_accounts')) . '"><span class="inner">' . rcube::Q($this->gettext('choose_accounts')) . '</span></a>';
        $html .= '</div>';
        $html .= '<div id="folderlist-content" class="scroller">';
        $html .= '<div id="mailboxlist-container"><ul id="mailboxlist" class="treelist listing folderlist">';
        foreach (self::UNIFIED_FOLDERS as $fkey => $fmeta) {
            $active = $folder === $fkey ? ' selected' : '';
            $furl = './?_task=mail&amp;_action=plugin.unified_inbox&amp;_folder=' . $fkey;
            $badge = '';
            if (($fkey === 'inbox' || $fkey === 'unread') && $folder === $fkey && $folder_unread_count > 0) {
                $badge = '<span class="unreadcount">' . $folder_unread_count . '</span>';
            }
            $html .= '<li class="mailbox ' . $fmeta['icon'] . $active . ($badge !== '' ? ' unread' : '') . '"><a href="' . $furl . '">'
                . rcube::Q($this->gettext($fmeta['label'])) . $badge . '</a></li>';
        }
        $html .= '</ul></div>';
        $html .= '</div></div>';

        // 2. Message List Column (#layout-list) matching Elastic's mail.html
        $list_selected = $selected_message ? '' : ' selected';
        $html .= '<div id="layout-list" class="listbox unified-elastic-list' . $list_selected . '">';
        $html .= '<div id="messagelist-header" class="header">';
        $html .= '<a class="button icon task-menu-button" href="#menu"><span class="inner">Menu</span></a>';
        $html .= '<a class="button icon back-sidebar-button folders" href="#sidebar"><span class="inner">Folders</span></a>';
        $html .= '<span class="header-title">' . rcube::Q($folder_title) . '</span>';
        $html .= '<a class="button icon toolbar-button refresh" href="./?_task=mail&amp;_action=plugin.unified_inbox&amp;_refresh=1' . $filter_qs . '" title="' . rcube::Q($this->gettext('refresh')) . '"><span class="inner">' . rcube::Q($this->gettext('refresh')) . '</span></a>';
        $html .= '</div>';

        $html .= '<form method="get" action="./" class="searchbar menu unified-searchbar">';
        $html .= '<input type="hidden" name="_task" value="mail">';
        $html .= '<input type="hidden" name="_action" value="plugin.unified_inbox">';
        $html .= '<input type="hidden" name="_folder" value="' . rcube::Q($folder) . '">';
        $html .= '<input type="search" name="_q" value="' . rcube::Q($search_query) . '" placeholder="' . rcube::Q($this->gettext('search_placeholder')) . '">';
        $html .= '<button type="submit" class="button icon search" title="' . rcube::Q($this->gettext('apply_filters')) . '"><span class="inner">' . rcube::Q($this->gettext('apply_filters')) . '</span></button>';
        if ($search_query !== '') {
            $html .= '<a class="button icon reset" title="' . rcube::Q($this->gettext('clear_filters')) . '" href="./?_task=mail&amp;_action=plugin.unified_inbox&amp;_folder=' . $folder . '"><span class="inner">' . rcube::Q($this->gettext('clear_filters')) . '</span></a>';
        }
        $html .= '</form>';

        if ($errors) {
            $html .= '<div class="ui-alert unified-inline-alert">' . rcube::Q(implode(' | ', $errors)) . '</div>';
        }

        $html .= '<div id="messagelist-content" class="scroller">';
        if (!$messages) {
            $html .= '<div class="unified-empty-list">' . rcube::Q($this->gettext('no_messages')) . '</div>';
        } else {
            $html .= '<table id="messagelist" class="listing messagelist sortheader fixedheader unified-elastic-messagelist"><tbody>';
            foreach ($messages as $message) {
                $date = $message['timestamp'] ? date('Y-m-d H:i', $message['timestamp']) : '';
                $is_selected = $selected_message
                    && $selected_message['account_key'] === $message['account_key']
                    && (int) $selected_message['uid'] === (int) $message['uid']
                    && $selected_message['folder'] === $message['folder'];

                $open_url = './?_task=mail&amp;_action=plugin.unified_inbox&amp;_page=' . $page
                    . '&amp;_account=' . rawurlencode($message['account_key'])
                    . '&amp;_mbox=' . rawurlencode($message['folder'])
                    . '&amp;_uid=' . (int) $message['uid'] . $filter_qs;

                $row_classes = ['message'];
                if (empty($message['seen'])) {
                    $row_classes[] = 'unread';
                }
                if (!empty($message['flagged'])) {
                    $row_classes[] = 'flagged';
                }
                if ($is_selected) {
                    $row_classes[] = 'selected focused';
                }

                $html .= '<tr class="' . implode(' ', $row_classes) . '">';
                $html .= '<td class="subject"><a href="' . $open_url . '"' . ($is_selected ? ' aria-current="true"' : '') . '>';
                $html .= '<span class="fromto"><span class="adr">' . rcube::Q($message['from']) . '</span><span class="date">' . rcube::Q($date) . '</span></span>';
                $html .= '<span class="subject"><span class="subject-text">' . rcube::Q($message['subject'] ?: '(no subject)') . '</span></span>';
                $html .= '<span class="unified-row-origin">' . rcube::Q($message['account']) . (!empty($message['flagged']) ? ' · ★' : '') . '</span>';
                $html .= '</a></td></tr>';
            }
            $html .= '</tbody></table>';
        }
        $html .= '</div>';

        $html .= '<div class="footer pagenav">';
        if ($page > 1) {
            $html .= '<a class="button icon prevpage" href="./?_task=mail&amp;_action=plugin.unified_inbox&amp;_page=' . ($page - 1) . $filter_qs . '" title="' . rcube::Q($this->gettext('previous')) . '"><span class="inner">' . rcube::Q($this->gettext('previous')) . '</span></a>';
        }
        $html .= '<span class="count-display">' . rcube::Q($folder_title) . ' · ' . $total_loaded . '</span>';
        if ($total_loaded > $page * $per_page) {
            $html .= '<a class="button icon nextpage" href="./?_task=mail&amp;_action=plugin.unified_inbox&amp;_page=' . ($page + 1) . $filter_qs . '" title="' . rcube::Q($this->gettext('next')) . '"><span class="inner">' . rcube::Q($this->gettext('next')) . '</span></a>';
        }
        $html .= '</div></div>';

        // 3. Reading / Action / Reply Pane (#layout-content) matching Elastic's mail.html / message.html
        $content_selected = $selected_message ? ' selected' : '';
        $html .= '<div id="layout-content" class="unified-elastic-content' . $content_selected . '">';
        if (!$selected_message) {
            $html .= '<div class="header"><a class="button icon back-list-button" href="#back"><span class="inner">Back</span></a><span class="header-title">' . rcube::Q($folder_title) . '</span></div>';
            $html .= '<div class="content frame-content unified-reader-empty" role="main"><span class="hint">' . rcube::Q($this->gettext('select_message_hint')) . '</span></div>';
        } elseif ($is_reply_view) {
            $html .= $this->render_reply_pane($rc, $account_by_key[$selected_account_key], $selected_uid, $selected_mbox, $folder, $page, $reply_all);
        } else {
            $html .= $this->render_message_pane($rc, $account_by_key[$selected_account_key], $selected_uid, $selected_mbox, $folder, $page, $filter_account, $filter_qs, $load_images);
        }
        $html .= '</div>';

        return $html;
    }

    private function render_message_pane(
        rcmail $rc,
        array $account,
        int $uid,
        string $mailbox,
        string $folder,
        int $page,
        string $filter_account,
        string $filter_qs,
        bool $load_images
    ): string {
        try {
            $reader = new UnifiedInboxImapReader($rc, $account);
            $message = $reader->fetch_message($uid, $mailbox, $load_images);
            $folders = $reader->list_folders();
            $token = rcube::Q($rc->get_request_token());

            $base_url = './?_task=mail&amp;_action=plugin.unified_inbox&amp;_page=' . $page
                . '&amp;_account=' . rawurlencode($account['key'])
                . '&amp;_mbox=' . rawurlencode($mailbox)
                . '&amp;_uid=' . $uid . $filter_qs;

            $html = '<div class="header" role="toolbar">';
            $html .= '<a class="button icon back-list-button" href="./?_task=mail&amp;_action=plugin.unified_inbox&amp;_page=' . $page . $filter_qs . '"><span class="inner">Back</span></a>';
            $html .= '<div id="mailtoolbar" class="toolbar menu unified-toolbar" role="toolbar">';
            $html .= '<a class="button reply" href="./?_task=mail&amp;_action=plugin.unified_inbox_reply&amp;_folder=' . rawurlencode($folder) . '&amp;_page=' . $page . '&amp;_account=' . rawurlencode($account['key']) . '&amp;_mbox=' . rawurlencode($mailbox) . '&amp;_uid=' . $uid . '"><span class="inner">' . rcube::Q($this->gettext('reply')) . '</span></a>';
            $html .= '<a class="button reply-all" href="./?_task=mail&amp;_action=plugin.unified_inbox_reply&amp;_all=1&amp;_folder=' . rawurlencode($folder) . '&amp;_page=' . $page . '&amp;_account=' . rawurlencode($account['key']) . '&amp;_mbox=' . rawurlencode($mailbox) . '&amp;_uid=' . $uid . '"><span class="inner">' . rcube::Q($this->gettext('reply_all')) . '</span></a>';

            $seen_op = !empty($message['seen']) ? 'mark_unread' : 'mark_read';
            $seen_label = !empty($message['seen']) ? $this->gettext('mark_unread') : $this->gettext('mark_read');
            $seen_cls = !empty($message['seen']) ? 'unread' : 'read';
            $html .= $this->op_form($token, $account['key'], $uid, $mailbox, $folder, $page, $filter_account, $seen_op, $seen_label, $seen_cls);

            $flag_op = !empty($message['flagged']) ? 'unflag' : 'flag';
            $flag_label = !empty($message['flagged']) ? $this->gettext('unflag') : $this->gettext('flag');
            $html .= $this->op_form($token, $account['key'], $uid, $mailbox, $folder, $page, $filter_account, $flag_op, $flag_label, 'flag');

            if (count($folders) > 1) {
                $html .= '<form method="post" action="./?_task=mail&amp;_action=plugin.unified_inbox_op" class="unified-inline-form unified-move-form">';
                $html .= '<input type="hidden" name="_token" value="' . $token . '">';
                $html .= '<input type="hidden" name="_account" value="' . rcube::Q($account['key']) . '">';
                $html .= '<input type="hidden" name="_uid" value="' . $uid . '">';
                $html .= '<input type="hidden" name="_mbox" value="' . rcube::Q($mailbox) . '">';
                $html .= '<input type="hidden" name="_folder" value="' . rcube::Q($folder) . '">';
                $html .= '<input type="hidden" name="_page" value="' . $page . '">';
                $html .= '<input type="hidden" name="_filter_account" value="' . rcube::Q($filter_account) . '">';
                $html .= '<input type="hidden" name="_op" value="move">';
                $html .= '<select name="_target_mbox" class="custom-select custom-select-sm" aria-label="' . rcube::Q($this->gettext('move_to')) . '">';
                foreach ($folders as $target) {
                    if (strcasecmp($target, $mailbox) === 0) {
                        continue;
                    }
                    $html .= '<option value="' . rcube::Q($target) . '">' . rcube::Q($target) . '</option>';
                }
                $html .= '</select><button type="submit" class="button move" title="' . rcube::Q($this->gettext('move')) . '"><span class="inner">' . rcube::Q($this->gettext('move')) . '</span></button></form>';
            }

            $html .= $this->op_form($token, $account['key'], $uid, $mailbox, $folder, $page, $filter_account, 'delete', $this->gettext('delete'), 'delete');
            $html .= '</div></div>';

            $html .= '<div class="content frame-content" role="main">';
            $html .= '<div id="message-header">';
            $html .= '<h2 class="subject">' . rcube::Q($message['subject'] ?: '(no subject)') . '</h2>';
            $html .= '<div class="header"><div class="header-content">';
            $html .= '<table class="header-headers headers-table"><tbody>';
            $html .= '<tr><td class="header-title">' . rcube::Q($this->gettext('from')) . '</td><td class="header">' . rcube::Q($message['from']) . '</td></tr>';
            if ($message['to'] !== '') {
                $html .= '<tr><td class="header-title">To</td><td class="header">' . rcube::Q($message['to']) . '</td></tr>';
            }
            if ($message['cc'] !== '') {
                $html .= '<tr><td class="header-title">Cc</td><td class="header">' . rcube::Q($message['cc']) . '</td></tr>';
            }
            $html .= '<tr><td class="header-title">' . rcube::Q($this->gettext('date')) . '</td><td class="header">' . rcube::Q($message['date']) . '</td></tr>';
            $html .= '<tr><td class="header-title">' . rcube::Q($this->gettext('account')) . '</td><td class="header">' . rcube::Q($account['label']) . ' · ' . rcube::Q($mailbox) . '</td></tr>';
            $html .= '</tbody></table></div></div></div>';

            $html .= '<div id="message-content"><div class="rightcol">';
            if (!empty($message['has_remote_images']) && !$load_images) {
                $html .= '<div id="message-objects"><div class="notice">'
                    . '<span>Remote images are blocked to protect your privacy.</span>'
                    . '<a class="btn btn-sm btn-secondary button" href="' . $base_url . '&amp;_load_images=1">' . rcube::Q($this->gettext('load_images')) . '</a>'
                    . '</div></div>';
            }
            if (!empty($message['attachments'])) {
                $html .= '<ul id="attachment-list" class="attachmentslist unified-attachments">';
                foreach ($message['attachments'] as $att) {
                    $size_kb = $att['size'] > 0 ? ' (' . max(1, (int) round($att['size'] / 1024)) . ' KB)' : '';
                    $html .= '<li class="attachment"><span>' . rcube::Q($att['filename']) . rcube::Q($size_kb) . '</span></li>';
                }
                $html .= '</ul>';
            }
            $html .= '<div id="messagebody" class="unified-message-body">' . $message['body_html'] . '</div>';
            $html .= '</div></div></div>';
            return $html;
        } catch (Throwable $e) {
            rcube::raise_error([
                'code' => 500, 'type' => 'php', 'file' => __FILE__, 'line' => __LINE__,
                'message' => 'Unified Inbox message open failed: ' . $e->getMessage(),
            ], true, false);
            return '<div class="header"><span class="header-title">Error</span></div>'
                . '<div class="content frame-content"><div class="ui-alert">' . rcube::Q($this->gettext('message_unavailable')) . '</div></div>';
        }
    }

    private function render_reply_pane(
        rcmail $rc,
        array $account,
        int $uid,
        string $mailbox,
        string $folder,
        int $page,
        bool $reply_all
    ): string {
        try {
            $reader = new UnifiedInboxImapReader($rc, $account);
            $ctx = $reader->fetch_reply_context($uid, $mailbox, $reply_all);
        } catch (Throwable $e) {
            return '<div class="header"><span class="header-title">Reply</span></div>'
                . '<div class="scroller"><div class="ui-alert">' . rcube::Q($e->getMessage()) . '</div></div>';
        }

        $from_display = $account['identity_name'] !== ''
            ? $account['identity_name'] . ' <' . $account['email'] . '>'
            : $account['email'];

        $html = '<div class="header"><a class="button icon back-list-button" href="./?_task=mail&amp;_action=plugin.unified_inbox&amp;_folder=' . rawurlencode($folder) . '&amp;_page=' . $page . '"><span class="inner">Back</span></a>'
            . '<span class="header-title">' . rcube::Q($reply_all ? $this->gettext('reply_all') : $this->gettext('reply')) . '</span></div>';
        $html .= '<div class="scroller unified-reply-wrap">';
        $html .= '<p class="hint">' . rcube::Q($this->gettext('reply_identity_note')) . ' <strong>' . rcube::Q($from_display) . '</strong></p>';
        $html .= '<form method="post" action="./?_task=mail&amp;_action=plugin.unified_inbox_reply" class="unified-reply-form">';
        $html .= '<input type="hidden" name="_token" value="' . rcube::Q($rc->get_request_token()) . '">';
        $html .= '<input type="hidden" name="_account" value="' . rcube::Q($account['key']) . '">';
        $html .= '<input type="hidden" name="_uid" value="' . $uid . '">';
        $html .= '<input type="hidden" name="_mbox" value="' . rcube::Q($mailbox) . '">';
        $html .= '<input type="hidden" name="_folder" value="' . rcube::Q($folder) . '">';
        $html .= '<input type="hidden" name="_page" value="' . $page . '">';
        $html .= '<input type="hidden" name="_in_reply_to" value="' . rcube::Q($ctx['in_reply_to']) . '">';
        $html .= '<input type="hidden" name="_references" value="' . rcube::Q($ctx['references']) . '">';

        $html .= '<div class="unified-reply-grid">';
        $html .= '<label><span>' . rcube::Q($this->gettext('from')) . '</span><input type="text" class="form-control form-control-sm" readonly="readonly" value="' . rcube::Q($from_display) . '"></label>';
        $html .= '<label><span>To</span><input type="text" class="form-control form-control-sm" name="_to" required="required" value="' . rcube::Q($ctx['to']) . '"></label>';
        $html .= '<label><span>Cc</span><input type="text" class="form-control form-control-sm" name="_cc" value="' . rcube::Q($ctx['cc']) . '"></label>';
        $html .= '<label><span>' . rcube::Q($this->gettext('subject')) . '</span><input type="text" class="form-control form-control-sm" name="_subject" required="required" value="' . rcube::Q($ctx['subject']) . '"></label>';
        $html .= '</div>';

        $html .= '<div class="unified-reply-body"><textarea class="form-control" name="_body" rows="14">' . rcube::Q($ctx['quoted_body']) . '</textarea></div>';
        $html .= '<div class="unified-reply-actions">';
        $html .= '<button type="submit" class="btn btn-primary button mainaction">' . rcube::Q($this->gettext('send_reply')) . '</button> ';
        $html .= '<a class="btn btn-secondary button" href="./?_task=mail&amp;_action=plugin.unified_inbox&amp;_folder=' . rawurlencode($folder) . '&amp;_page=' . $page . '&amp;_account=' . rawurlencode($account['key']) . '&amp;_mbox=' . rawurlencode($mailbox) . '&amp;_uid=' . $uid . '">' . rcube::Q($this->gettext('cancel')) . '</a>';
        $html .= '</div></form></div>';

        return $html;
    }

    private function op_form(
        string $token,
        string $account_key,
        int $uid,
        string $mailbox,
        string $folder,
        int $page,
        string $filter_account,
        string $op,
        string $label,
        string $extra_class = ''
    ): string {
        $btn_class = 'button' . ($extra_class !== '' ? ' ' . $extra_class : '');
        return '<form method="post" action="./?_task=mail&amp;_action=plugin.unified_inbox_op" class="unified-inline-form">'
            . '<input type="hidden" name="_token" value="' . $token . '">'
            . '<input type="hidden" name="_account" value="' . rcube::Q($account_key) . '">'
            . '<input type="hidden" name="_uid" value="' . $uid . '">'
            . '<input type="hidden" name="_mbox" value="' . rcube::Q($mailbox) . '">'
            . '<input type="hidden" name="_folder" value="' . rcube::Q($folder) . '">'
            . '<input type="hidden" name="_page" value="' . $page . '">'
            . '<input type="hidden" name="_filter_account" value="' . rcube::Q($filter_account) . '">'
            . '<input type="hidden" name="_op" value="' . rcube::Q($op) . '">'
            . '<button type="submit" class="' . $btn_class . '" title="' . rcube::Q($label) . '"'
            . ($op === 'delete' ? ' data-confirm="' . rcube::Q($this->gettext('confirm_delete')) . '"' : '')
            . '><span class="inner">' . rcube::Q($label) . '</span></button></form>';
    }
}
