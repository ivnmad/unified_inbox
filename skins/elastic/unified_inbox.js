/*
 * Integrate Unified Inbox with Gecka ident_switch 5.x without altering Gecka files.
 */
$(function () {
    var $switcher = $('select#ident_switch, select[name="_ident_switch"]').first();
    if ($switcher.length) {
        var sentinel = '__unified_inbox__';
        if (!$switcher.find('option').filter(function () { return this.value === sentinel; }).length) {
            $('<option>', { value: sentinel, text: 'Unified Inbox' }).prependTo($switcher);
        }

        var geckaHandler = $switcher[0].onchange;
        $switcher[0].onchange = function (event) {
            if (this.value === sentinel) {
                window.location.href = './?_task=mail&_action=plugin.unified_inbox';
                return false;
            }
            if (typeof geckaHandler === 'function') {
                return geckaHandler.call(this, event);
            }
        };
    }

    $('#unified-select-all').on('click', function () {
        $('#unified-inbox input[name="_accounts[]"]').prop('checked', true);
    });
    $('#unified-select-none').on('click', function () {
        $('#unified-inbox input[name="_accounts[]"]').prop('checked', false);
    });

    /* Confirm destructive operations via Roundcube/browser confirmation when requested. */
    $('#unified-inbox').on('click', 'button[data-confirm]', function (event) {
        var msg = $(this).attr('data-confirm');
        if (msg && !window.confirm(msg)) {
            event.preventDefault();
            return false;
        }
    });
});

/* Fit the two-pane work area into Roundcube's available viewport height. */
$(function () {
    var $app = $('#unified-inbox.unified-inbox-app');
    if (!$app.length) {
        return;
    }

    var fitUnifiedInbox = function () {
        var top = $app[0].getBoundingClientRect().top;
        var available = Math.floor(window.innerHeight - top - 14);
        $app.css({ height: Math.max(320, available) + 'px', maxHeight: 'none' });
    };

    fitUnifiedInbox();
    $(window).on('resize.unifiedInboxLayout', fitUnifiedInbox);
});
