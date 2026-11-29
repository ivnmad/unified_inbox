/*
 * Integrate Unified Inbox with Gecka ident_switch 5.x without altering Gecka files.
 */
$(function () {
    var sentinel = '__unified_inbox__';
    var isUnifiedActive = window.location.search.indexOf('plugin.unified_inbox') !== -1;

    // Wrap Gecka's global switch function so inline onchange="plugin_switchIdent_switch(this.value)"
    // routes __unified_inbox__ to Unified Inbox regardless of script execution order.
    if (typeof window.plugin_switchIdent_switch === 'function' && !window.plugin_switchIdent_switch.__unifiedWrapped) {
        var origSwitch = window.plugin_switchIdent_switch;
        var wrappedSwitch = function (val) {
            if (val === sentinel) {
                window.location.href = './?_task=mail&_action=plugin.unified_inbox';
                return false;
            }
            return origSwitch.apply(this, arguments);
        };
        wrappedSwitch.__unifiedWrapped = true;
        window.plugin_switchIdent_switch = wrappedSwitch;
    }

    var attachUnifiedOption = function () {
        var $switcher = $('#plugin-ident_switch-account, select#ident_switch, select[name="_ident_switch"]').first();
        if (!$switcher.length) {
            return false;
        }

        if (!$switcher.find('option').filter(function () { return this.value === sentinel; }).length) {
            $('<option>', { value: sentinel, text: 'Unified Inbox' }).prependTo($switcher);
        }

        if (isUnifiedActive) {
            $switcher.val(sentinel);
        }

        if (!$switcher.data('unifiedBound')) {
            $switcher.data('unifiedBound', true);
            $switcher.on('change.unifiedInbox', function () {
                if (this.value === sentinel) {
                    window.location.href = './?_task=mail&_action=plugin.unified_inbox';
                    return false;
                }
            });
        }
        return true;
    };

    if (!attachUnifiedOption()) {
        // Fallback in case Gecka's DOM placement runs slightly later.
        setTimeout(attachUnifiedOption, 50);
    }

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
