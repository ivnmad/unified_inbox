/*
 * Integrate Unified Inbox with Gecka ident_switch 5.x without altering Gecka files.
 * Works regardless of plugin load order in Roundcube's $config['plugins'] array.
 */
(function () {
    var sentinel = '__unified_inbox__';
    var isUnifiedActive = window.location.search.indexOf('plugin.unified_inbox') !== -1;

    // 1. Capture-phase listener fires before Gecka's inline onchange="plugin_switchIdent_switch(this.value)".
    document.addEventListener('change', function (event) {
        var target = event.target;
        if (!target || target.tagName !== 'SELECT') {
            return;
        }
        if (target.id === 'plugin-ident_switch-account' || target.id === 'ident_switch' || target.name === '_ident_switch') {
            if (target.value === sentinel) {
                event.stopImmediatePropagation();
                event.preventDefault();
                window.location.href = './?_task=mail&_action=plugin.unified_inbox';
            }
        }
    }, true);

    var wrapGeckaFunction = function () {
        if (typeof window.plugin_switchIdent_switch === 'function' && !window.plugin_switchIdent_switch.__unifiedWrapped) {
            var origSwitch = window.plugin_switchIdent_switch;
            var wrapped = function (val) {
                if (val === sentinel) {
                    window.location.href = './?_task=mail&_action=plugin.unified_inbox';
                    return false;
                }
                return origSwitch.apply(this, arguments);
            };
            wrapped.__unifiedWrapped = true;
            window.plugin_switchIdent_switch = wrapped;
        }
    };

    var attachUnifiedOption = function () {
        wrapGeckaFunction();

        var $switcher = $('#plugin-ident_switch-account, select#ident_switch, select[name="_ident_switch"]').first();
        if (!$switcher.length) {
            return false;
        }

        var $existing = $switcher.find('option').filter(function () {
            return this.value === sentinel;
        });

        if (!$existing.length) {
            var $opt = $('<option>', { value: sentinel, text: 'Unified Inbox' });
            $opt.data('orig-text', 'Unified Inbox');
            $opt.prependTo($switcher);
        } else {
            $existing.data('orig-text', 'Unified Inbox');
        }

        if (isUnifiedActive) {
            $switcher.val(sentinel);
        }

        return true;
    };

    $(function () {
        attachUnifiedOption();
        // Run again after Gecka's own DOMReady handler finishes moving #ident-switch-wrapper.
        setTimeout(attachUnifiedOption, 0);
        setTimeout(attachUnifiedOption, 120);

        $('#unified-select-all').on('click', function () {
            $('#unified-inbox input[name="_accounts[]"]').prop('checked', true);
        });
        $('#unified-select-none').on('click', function () {
            $('#unified-inbox input[name="_accounts[]"]').prop('checked', false);
        });

        $('#unified-inbox, #layout-content').on('click', 'button[data-confirm]', function (event) {
            var msg = $(this).attr('data-confirm');
            if (msg && !window.confirm(msg)) {
                event.preventDefault();
                return false;
            }
        });
    });

    $(window).on('load', attachUnifiedOption);
})();
