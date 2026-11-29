<?php

/**
 * Unified Inbox - Thunderbird-style multi-account inbox for Roundcube.
 *
 * Independent Roundcube plugin working alongside Gecka ident_switch without
 * modifying Gecka tables or Roundcube core files.
 *
 * @version 0.2.0
 * @license GPL-3.0-or-later
 */
require_once __DIR__ . '/lib/UnifiedInboxAccountProvider.php';
require_once __DIR__ . '/lib/UnifiedInboxCache.php';
require_once __DIR__ . '/lib/UnifiedInboxImapReader.php';
require_once __DIR__ . '/lib/UnifiedInboxMailer.php';

class unified_inbox extends rcube_plugin
{
    public $task = 'mail|settings';

    public function init()
    {
        $this->load_config();
        $this->add_texts('localization/', true);
        $this->include_stylesheet('skins/elastic/unified_inbox.css');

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

    /** Add Unified Inbox to Gecka ident_switch 5.x selector on mail pages. */
    public function integrate_gecka_switcher($args)
    {
        if (($args['template'] ?? '') === 'mail') {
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
        $this->send_plugin_page('Unified Inbox');
    }

    public function preferences_action()
    {
        $this->send_plugin_page($this->gettext('settings'));
    }

    public function message_action()
    {
        $this->send_plugin_page('Unified Inbox - Message');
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
            $page = max(1, (int) rcube_utils::get_input_value('_page', rcube_utils::INPUT_POST));

            $account = $this->find_selected_account($accounts, $selected, $account_key);
            if (!$account) {
                $rc->output->show_message($this->gettext('account_unavailable'), 'error');
                $rc->output->redirect(['_task' => 'mail', '_action' => 'plugin.unified_inbox', '_page' => $page]);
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

                $rc->output->show_message($this->gettext('reply_sent'), 'confirmation');
                $rc->output->redirect([
                    '_task'    => 'mail',
                    '_action'  => 'plugin.unified_inbox',
                    '_page'    => $page,
                    '_account' => $account_key,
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

        $this->send_plugin_page('Unified Inbox - Reply');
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
        $op = (string) rcube_utils::get_input_value('_op', rcube_utils::INPUT_POST);
        $target_mbox = trim((string) rcube_utils::get_input_value('_target_mbox', rcube_utils::INPUT_POST));
        $page = max(1, (int) rcube_utils::get_input_value('_page', rcube_utils::INPUT_POST));
        $filter_account = (string) rcube_utils::get_input_value('_filter_account', rcube_utils::INPUT_POST);

        $account = $this->find_selected_account($accounts, $selected, $account_key);
        if (!$account || $uid < 1) {
            $rc->output->show_message($this->gettext('message_unavailable'), 'error');
            $rc->output->redirect(['_task' => 'mail', '_action' => 'plugin.unified_inbox', '_page' => $page]);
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
            '_page'   => $page,
        ];
        if ($filter_account !== '') {
            $redirect['_filter_account'] = $filter_account;
        }
        if ($keep_selection) {
            $redirect['_account'] = $account_key;
            $redirect['_uid'] = $uid;
        }
        $rc->output->redirect($redirect);
    }

    private function send_plugin_page(string $title): void
    {
        $rc = rcmail::get_instance();
        $this->register_handler('plugin.unified_inbox_body', [$this, 'page_body']);
        $this->register_handler('plugin.body', [$this, 'page_body']);
        $this->include_script('skins/elastic/unified_inbox.js');
        $rc->output->set_pagetitle($title);
        $rc->output->send('plugin');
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
        if ($rc->action === 'plugin.unified_inbox_reply') {
            return $this->render_reply();
        }
        if ($rc->task === 'settings' || $rc->action === 'plugin.unified_inbox_prefs') {
            return $this->render_preferences();
        }
        return $this->render_inbox();
    }

    private function cache(): UnifiedInboxCache
    {
        $ttl = (int) rcmail::get_instance()->config->get('unified_inbox_cache_ttl', 60);
        return new UnifiedInboxCache($ttl);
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
            $html .= '<button type="button" class="button" id="unified-select-all">' . rcube::Q($this->gettext('select_all')) . '</button> ';
            $html .= '<button type="button" class="button" id="unified-select-none">' . rcube::Q($this->gettext('deselect_all')) . '</button>';
            $html .= '</div>';
            $html .= '<div class="unified-account-list">';
            foreach ($accounts as $account) {
                $checked = in_array($account['key'], $selected, true) ? ' checked="checked"' : '';
                $html .= '<label><input type="checkbox" name="_accounts[]" value="' . rcube::Q($account['key']) . '"' . $checked . '> '
                    . '<strong>' . rcube::Q($account['label']) . '</strong> '
                    . '<span class="hint">(' . rcube::Q($account['email']) . ' — ' . rcube::Q($account['host']) . ':' . (int) $account['port'] . ')</span></label>';
            }
            $html .= '</div>';
            $html .= '<p><button type="submit" class="button mainaction">' . rcube::Q($this->gettext('save_selection')) . '</button> ';
            $html .= '<a class="button" href="./?_task=mail&amp;_action=plugin.unified_inbox">' . rcube::Q($this->gettext('open_unified_inbox')) . '</a></p>';
            $html .= '</form>';
        }

        $html .= '</div>';
        return $html;
    }

    private function render_reply(): string
    {
        $rc = rcmail::get_instance();
        $accounts = (new UnifiedInboxAccountProvider($rc))->get_accounts();
        $selected = $this->selected_accounts($accounts);
        $account_key = (string) rcube_utils::get_input_value('_account', rcube_utils::INPUT_GET);
        $uid = (int) rcube_utils::get_input_value('_uid', rcube_utils::INPUT_GET);
        $page = max(1, (int) rcube_utils::get_input_value('_page', rcube_utils::INPUT_GET));
        $reply_all = (int) rcube_utils::get_input_value('_all', rcube_utils::INPUT_GET) === 1;

        $account = $this->find_selected_account($accounts, $selected, $account_key);
        if (!$account || $uid < 1) {
            return '<div id="unified-inbox" class="boxcontent"><div class="ui-alert">'
                . rcube::Q($this->gettext('message_unavailable'))
                . '</div><p><a class="button" href="./?_task=mail&amp;_action=plugin.unified_inbox">'
                . rcube::Q($this->gettext('back_to_unified')) . '</a></p></div>';
        }

        try {
            $reader = new UnifiedInboxImapReader($rc, $account);
            $ctx = $reader->fetch_reply_context($uid, 'INBOX', $reply_all);
        } catch (Throwable $e) {
            return '<div id="unified-inbox" class="boxcontent"><div class="ui-alert">'
                . rcube::Q($e->getMessage())
                . '</div><p><a class="button" href="./?_task=mail&amp;_action=plugin.unified_inbox">'
                . rcube::Q($this->gettext('back_to_unified')) . '</a></p></div>';
        }

        $from_display = $account['identity_name'] !== ''
            ? $account['identity_name'] . ' <' . $account['email'] . '>'
            : $account['email'];

        $html = '<div id="unified-inbox" class="boxcontent unified-reply-wrap">';
        $html .= '<div class="unified-inbox-heading"><h2>' . rcube::Q($reply_all ? $this->gettext('reply_all') : $this->gettext('reply')) . '</h2>';
        $html .= '<p class="hint">' . rcube::Q($this->gettext('reply_identity_note')) . ' <strong>' . rcube::Q($from_display) . '</strong></p></div>';
        $html .= '<form method="post" action="./?_task=mail&amp;_action=plugin.unified_inbox_reply" class="unified-reply-form">';
        $html .= '<input type="hidden" name="_token" value="' . rcube::Q($rc->get_request_token()) . '">';
        $html .= '<input type="hidden" name="_account" value="' . rcube::Q($account_key) . '">';
        $html .= '<input type="hidden" name="_uid" value="' . $uid . '">';
        $html .= '<input type="hidden" name="_page" value="' . $page . '">';
        $html .= '<input type="hidden" name="_in_reply_to" value="' . rcube::Q($ctx['in_reply_to']) . '">';
        $html .= '<input type="hidden" name="_references" value="' . rcube::Q($ctx['references']) . '">';

        $html .= '<div class="unified-reply-grid">';
        $html .= '<label><span>' . rcube::Q($this->gettext('from')) . '</span><input type="text" readonly="readonly" value="' . rcube::Q($from_display) . '"></label>';
        $html .= '<label><span>To</span><input type="text" name="_to" required="required" value="' . rcube::Q($ctx['to']) . '"></label>';
        $html .= '<label><span>Cc</span><input type="text" name="_cc" value="' . rcube::Q($ctx['cc']) . '"></label>';
        $html .= '<label><span>' . rcube::Q($this->gettext('subject')) . '</span><input type="text" name="_subject" required="required" value="' . rcube::Q($ctx['subject']) . '"></label>';
        $html .= '</div>';

        $html .= '<div class="unified-reply-body"><textarea name="_body" rows="14">' . rcube::Q($ctx['quoted_body']) . '</textarea></div>';
        $html .= '<div class="unified-reply-actions">';
        $html .= '<button type="submit" class="button mainaction">' . rcube::Q($this->gettext('send_reply')) . '</button> ';
        $html .= '<a class="button" href="./?_task=mail&amp;_action=plugin.unified_inbox&amp;_page=' . $page . '&amp;_account=' . rawurlencode($account_key) . '&amp;_uid=' . $uid . '">' . rcube::Q($this->gettext('cancel')) . '</a>';
        $html .= '</div></form></div>';

        return $html;
    }

    private function render_inbox(): string
    {
        $rc = rcmail::get_instance();
        $accounts = (new UnifiedInboxAccountProvider($rc))->get_accounts();
        $selected = $this->selected_accounts($accounts);

        $page = max(1, (int) rcube_utils::get_input_value('_page', rcube_utils::INPUT_GET));
        $selected_account_key = (string) rcube_utils::get_input_value('_account', rcube_utils::INPUT_GET);
        $selected_uid = (int) rcube_utils::get_input_value('_uid', rcube_utils::INPUT_GET);
        $load_images = (int) rcube_utils::get_input_value('_load_images', rcube_utils::INPUT_GET) === 1;
        $filter_account = (string) rcube_utils::get_input_value('_filter_account', rcube_utils::INPUT_GET);
        $unread_only = (int) rcube_utils::get_input_value('_unread', rcube_utils::INPUT_GET) === 1;
        $search_query = trim((string) rcube_utils::get_input_value('_q', rcube_utils::INPUT_GET));
        $force_refresh = (int) rcube_utils::get_input_value('_refresh', rcube_utils::INPUT_GET) === 1;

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
                $cached = $force_refresh ? null : $cache->get($account['key'], $fetch_limit);
                if (is_array($cached)) {
                    $account_messages = $cached;
                } else {
                    $reader = new UnifiedInboxImapReader($rc, $account);
                    $account_messages = $reader->latest_headers($fetch_limit);
                    $cache->set($account['key'], $fetch_limit, $account_messages);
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

        if ($unread_only) {
            $messages = array_values(array_filter($messages, static function (array $m): bool {
                return empty($m['seen']);
            }));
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

        $total_loaded = count($messages);
        $messages = array_slice($messages, ($page - 1) * $per_page, $per_page);

        $selected_message = null;
        if ($selected_uid > 0 && isset($account_by_key[$selected_account_key])
            && in_array($selected_account_key, $selected, true)) {
            foreach ($messages as $candidate) {
                if ($candidate['account_key'] === $selected_account_key && (int) $candidate['uid'] === $selected_uid) {
                    $selected_message = $candidate;
                    break;
                }
            }
        }

        $filter_qs = ($filter_account !== '' ? '&amp;_filter_account=' . rawurlencode($filter_account) : '')
            . ($unread_only ? '&amp;_unread=1' : '')
            . ($search_query !== '' ? '&amp;_q=' . rawurlencode($search_query) : '');

        $html = '<div id="unified-inbox" class="boxcontent unified-inbox-app">';
        $html .= '<div class="unified-inbox-heading">';
        $html .= '<div class="unified-heading-row"><h2>Unified Inbox</h2>';
        $html .= '<div class="unified-heading-links"><a class="button" href="./?_task=mail&amp;_action=plugin.unified_inbox&amp;_refresh=1' . $filter_qs . '">' . rcube::Q($this->gettext('refresh')) . '</a> '
            . '<a class="button" href="./?_task=settings&amp;_action=plugin.unified_inbox_prefs">' . rcube::Q($this->gettext('choose_accounts')) . '</a></div></div>';

        // Account filter & search toolbar
        $html .= '<form method="get" action="./" class="unified-filter-bar">';
        $html .= '<input type="hidden" name="_task" value="mail">';
        $html .= '<input type="hidden" name="_action" value="plugin.unified_inbox">';
        $html .= '<select name="_filter_account" aria-label="' . rcube::Q($this->gettext('filter_account')) . '">';
        $html .= '<option value="">' . rcube::Q($this->gettext('all_selected_accounts')) . '</option>';
        foreach ($accounts as $account) {
            if (!in_array($account['key'], $selected, true)) {
                continue;
            }
            $sel = $filter_account === $account['key'] ? ' selected="selected"' : '';
            $html .= '<option value="' . rcube::Q($account['key']) . '"' . $sel . '>' . rcube::Q($account['label']) . '</option>';
        }
        $html .= '</select>';
        $html .= '<label class="unified-filter-check"><input type="checkbox" name="_unread" value="1"' . ($unread_only ? ' checked="checked"' : '') . '> ' . rcube::Q($this->gettext('unread_only')) . '</label>';
        $html .= '<input type="search" name="_q" value="' . rcube::Q($search_query) . '" placeholder="' . rcube::Q($this->gettext('search_placeholder')) . '">';
        $html .= '<button type="submit" class="button">' . rcube::Q($this->gettext('apply_filters')) . '</button>';
        if ($filter_account !== '' || $unread_only || $search_query !== '') {
            $html .= ' <a class="button" href="./?_task=mail&amp;_action=plugin.unified_inbox">' . rcube::Q($this->gettext('clear_filters')) . '</a>';
        }
        $html .= '</form></div>';

        if ($errors) {
            $html .= '<div class="ui-alert">' . rcube::Q(implode(' | ', $errors)) . '</div>';
        }

        $html .= '<div class="unified-inbox-layout">';
        $html .= '<section class="unified-inbox-list-pane" aria-label="Unified message list">';
        $html .= '<table class="records-table unified-messages"><thead><tr>';
        $html .= '<th>' . rcube::Q($this->gettext('date')) . '</th><th>' . rcube::Q($this->gettext('from')) . '</th><th>'
            . rcube::Q($this->gettext('subject')) . '</th><th>' . rcube::Q($this->gettext('account')) . '</th><th>'
            . rcube::Q($this->gettext('status')) . '</th></tr></thead><tbody>';

        if (!$messages) {
            $html .= '<tr><td colspan="5">' . rcube::Q($this->gettext('no_messages')) . '</td></tr>';
        } else {
            foreach ($messages as $message) {
                $date = $message['timestamp'] ? date('Y-m-d H:i', $message['timestamp']) : '';
                $is_selected = $selected_message
                    && $selected_message['account_key'] === $message['account_key']
                    && (int) $selected_message['uid'] === (int) $message['uid'];

                $open_url = './?_task=mail&amp;_action=plugin.unified_inbox&amp;_page=' . $page
                    . '&amp;_account=' . rawurlencode($message['account_key'])
                    . '&amp;_uid=' . (int) $message['uid'] . $filter_qs;

                $status_label = !empty($message['seen'])
                    ? (!empty($message['flagged']) ? 'Read · Flagged' : 'Read')
                    : (!empty($message['flagged']) ? 'Unread · Flagged' : 'Unread');

                $html .= '<tr' . ($is_selected ? ' class="selected"' : '') . '>'
                    . '<td class="unified-col-date"><span>' . rcube::Q($date) . '</span></td>'
                    . '<td class="unified-col-from"><span>' . rcube::Q($message['from']) . '</span></td>'
                    . '<td class="unified-col-subject"><a href="' . $open_url . '"' . ($is_selected ? ' aria-current="true"' : '') . '>' . rcube::Q($message['subject'] ?: '(no subject)') . '</a></td>'
                    . '<td class="unified-col-account"><span>' . rcube::Q($message['account']) . '</span></td>'
                    . '<td class="unified-col-status"><span class="unified-status' . (!empty($message['seen']) ? ' is-read' : ' is-unread') . (!empty($message['flagged']) ? ' is-flagged' : '') . '">' . rcube::Q($status_label) . '</span></td>'
                    . '</tr>';
            }
        }
        $html .= '</tbody></table>';

        $html .= '<div class="unified-inbox-pagination">';
        if ($page > 1) {
            $html .= '<a href="./?_task=mail&amp;_action=plugin.unified_inbox&amp;_page=' . ($page - 1) . $filter_qs . '">' . rcube::Q($this->gettext('previous')) . '</a> ';
        }
        if ($total_loaded > $page * $per_page) {
            $html .= '<a href="./?_task=mail&amp;_action=plugin.unified_inbox&amp;_page=' . ($page + 1) . $filter_qs . '">' . rcube::Q($this->gettext('next')) . '</a>';
        }
        $html .= '</div></section>';

        $html .= '<section class="unified-inbox-reader-pane" aria-label="Selected message">';
        if (!$selected_message) {
            $html .= '<div class="unified-reader-empty"><span class="hint">' . rcube::Q($this->gettext('select_message_hint')) . '</span></div>';
        } else {
            try {
                $account = $account_by_key[$selected_account_key];
                $reader = new UnifiedInboxImapReader($rc, $account);
                $message = $reader->fetch_message($selected_uid, 'INBOX', $load_images);
                $folders = $reader->list_folders();
                $token = rcube::Q($rc->get_request_token());

                $base_url = './?_task=mail&amp;_action=plugin.unified_inbox&amp;_page=' . $page
                    . '&amp;_account=' . rawurlencode($selected_account_key)
                    . '&amp;_uid=' . $selected_uid . $filter_qs;

                $html .= '<div class="unified-reader-toolbar">';
                // Phase 4 Reply / Reply All links
                $html .= '<a class="button mainaction" href="./?_task=mail&amp;_action=plugin.unified_inbox_reply&amp;_page=' . $page . '&amp;_account=' . rawurlencode($selected_account_key) . '&amp;_uid=' . $selected_uid . '">' . rcube::Q($this->gettext('reply')) . '</a> ';
                $html .= '<a class="button" href="./?_task=mail&amp;_action=plugin.unified_inbox_reply&amp;_all=1&amp;_page=' . $page . '&amp;_account=' . rawurlencode($selected_account_key) . '&amp;_uid=' . $selected_uid . '">' . rcube::Q($this->gettext('reply_all')) . '</a> ';

                // Phase 3 Mark Read / Unread & Flag / Unflag
                $seen_op = !empty($message['seen']) ? 'mark_unread' : 'mark_read';
                $seen_label = !empty($message['seen']) ? $this->gettext('mark_unread') : $this->gettext('mark_read');
                $html .= $this->op_form($token, $selected_account_key, $selected_uid, $page, $filter_account, $seen_op, $seen_label);

                $flag_op = !empty($message['flagged']) ? 'unflag' : 'flag';
                $flag_label = !empty($message['flagged']) ? $this->gettext('unflag') : $this->gettext('flag');
                $html .= $this->op_form($token, $selected_account_key, $selected_uid, $page, $filter_account, $flag_op, $flag_label);

                // Phase 3 Move to folder on originating account
                if (count($folders) > 1) {
                    $html .= '<form method="post" action="./?_task=mail&amp;_action=plugin.unified_inbox_op" class="unified-inline-form">';
                    $html .= '<input type="hidden" name="_token" value="' . $token . '">';
                    $html .= '<input type="hidden" name="_account" value="' . rcube::Q($selected_account_key) . '">';
                    $html .= '<input type="hidden" name="_uid" value="' . $selected_uid . '">';
                    $html .= '<input type="hidden" name="_mbox" value="INBOX">';
                    $html .= '<input type="hidden" name="_page" value="' . $page . '">';
                    $html .= '<input type="hidden" name="_filter_account" value="' . rcube::Q($filter_account) . '">';
                    $html .= '<input type="hidden" name="_op" value="move">';
                    $html .= '<select name="_target_mbox" aria-label="' . rcube::Q($this->gettext('move_to')) . '">';
                    foreach ($folders as $folder) {
                        if (strcasecmp($folder, 'INBOX') === 0) {
                            continue;
                        }
                        $html .= '<option value="' . rcube::Q($folder) . '">' . rcube::Q($folder) . '</option>';
                    }
                    $html .= '</select> <button type="submit" class="button">' . rcube::Q($this->gettext('move')) . '</button></form> ';
                }

                // Phase 3 Delete
                $html .= $this->op_form($token, $selected_account_key, $selected_uid, $page, $filter_account, 'delete', $this->gettext('delete'), 'delete');

                // Remote image control + clear selection
                if (!$load_images) {
                    $html .= ' <a class="button" href="' . $base_url . '&amp;_load_images=1">' . rcube::Q($this->gettext('load_images')) . '</a>';
                }
                $html .= ' <a class="button" href="./?_task=mail&amp;_action=plugin.unified_inbox&amp;_page=' . $page . $filter_qs . '">' . rcube::Q($this->gettext('clear_selection')) . '</a>';
                $html .= '</div>';

                $html .= '<article class="unified-reader-message">';
                $html .= '<h2>' . rcube::Q($message['subject'] ?: '(no subject)') . '</h2>';
                $html .= '<dl class="unified-message-meta">';
                $html .= '<dt>' . rcube::Q($this->gettext('from')) . '</dt><dd>' . rcube::Q($message['from']) . '</dd>';
                if ($message['to'] !== '') {
                    $html .= '<dt>To</dt><dd>' . rcube::Q($message['to']) . '</dd>';
                }
                if ($message['cc'] !== '') {
                    $html .= '<dt>Cc</dt><dd>' . rcube::Q($message['cc']) . '</dd>';
                }
                $html .= '<dt>' . rcube::Q($this->gettext('date')) . '</dt><dd>' . rcube::Q($message['date']) . '</dd>';
                $html .= '<dt>' . rcube::Q($this->gettext('account')) . '</dt><dd>' . rcube::Q($account['label']) . ' (' . rcube::Q($account['email']) . ')</dd>';
                $html .= '</dl><hr><div class="unified-message-body">' . $message['body_html'] . '</div></article>';
            } catch (Throwable $e) {
                rcube::raise_error([
                    'code' => 500, 'type' => 'php', 'file' => __FILE__, 'line' => __LINE__,
                    'message' => 'Unified Inbox message open failed: ' . $e->getMessage(),
                ], true, false);
                $html .= '<div class="ui-alert">' . rcube::Q($this->gettext('message_unavailable')) . '</div>';
            }
        }
        $html .= '</section></div>';
        $html .= '<p class="hint">' . rcube::Q($this->gettext('footer_note')) . '</p>';
        $html .= '</div>';

        return $html;
    }

    private function op_form(
        string $token,
        string $account_key,
        int $uid,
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
            . '<input type="hidden" name="_mbox" value="INBOX">'
            . '<input type="hidden" name="_page" value="' . $page . '">'
            . '<input type="hidden" name="_filter_account" value="' . rcube::Q($filter_account) . '">'
            . '<input type="hidden" name="_op" value="' . rcube::Q($op) . '">'
            . '<button type="submit" class="' . $btn_class . '"'
            . ($op === 'delete' ? ' data-confirm="' . rcube::Q($this->gettext('confirm_delete')) . '"' : '')
            . '>' . rcube::Q($label) . '</button></form> ';
    }
}
