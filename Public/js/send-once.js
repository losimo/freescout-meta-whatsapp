/**
 * Issue #86. A template form carrying data-metawhatsapp-send-once is posted
 * once per page: the first submit marks every send-once form then on the page and
 * disables all their submit buttons, and any later submit of any of them is
 * cancelled (#91: the server guard is per conversation, so a second template
 * clicked on the same page is held back here too).
 *
 * This used to be an inline onsubmit attribute, which FreeScout's
 * Content-Security-Policy (script-src 'self' 'nonce-...') blocks, so the
 * button never disabled. The file is served from 'self', and the listener is
 * delegated on document so it covers forms that are added to the page later.
 *
 * The server-side guard (PendingTemplate: a template blocks another one until
 * Meta accepts it, then for 60 seconds, or for ten minutes while Meta has not
 * answered) is what really protects against a double send; this only shows
 * the agent that the first click was taken.
 *
 * A template sent moments ago, by this agent or another one, is rendered
 * with its buttons disabled and data-metawhatsapp-available-at set to the
 * moment the server accepts another one (PendingTemplate). At that moment
 * the buttons come back and the "Template sent by" line goes, without a
 * reload. The check runs every second over whatever is on the page, so it
 * also covers a banner that window-state.js has just replaced.
 *
 * While Meta has not answered for the pending template, the moment is the
 * ten-minute ceiling, and the note carries data-metawhatsapp-pending-check,
 * the window-state endpoint. Every CHECK_EVERY seconds that endpoint is
 * asked again; once it says the template is no longer unresolved (Meta
 * accepted it, or it failed), every waiting element takes the moment it
 * gives, or is released at once when nothing is pending any more. If the
 * ceiling comes first, the hidden data-metawhatsapp-unconfirmed-at line is
 * shown, so the agent checks with the customer before sending again.
 */
(function () {
    'use strict';

    var AVAILABLE_AT   = 'data-metawhatsapp-available-at';
    var PENDING_CHECK  = 'data-metawhatsapp-pending-check';
    var UNCONFIRMED_AT = 'data-metawhatsapp-unconfirmed-at';
    var CHECK_EVERY    = 10;
    // Milliseconds. Without it a request that never answers keeps the
    // checking flag set, and the page never asks again.
    var CHECK_TIMEOUT  = 8000;
    var RELEASED       = '1970-01-01T00:00:00Z';

    // True while the element still has to wait. An unreadable moment does
    // not hold the buttons: the server guard refuses anyway if it is early.
    function waiting(element) {
        var at = Date.parse(element.getAttribute(AVAILABLE_AT) || '');

        return !isNaN(at) && at > new Date().getTime();
    }

    function releaseDue() {
        var elements = document.querySelectorAll('[' + AVAILABLE_AT + ']');

        for (var i = 0; i < elements.length; i++) {
            var element = elements[i];
            if (waiting(element)) {
                continue;
            }
            element.removeAttribute(AVAILABLE_AT);

            if (element.hasAttribute('data-metawhatsapp-pending-note')) {
                element.style.display = 'none';
                continue;
            }
            if (element.getAttribute('data-metawhatsapp-sent')) {
                continue;
            }
            var buttons = element.querySelectorAll('button[type=submit]');
            for (var j = 0; j < buttons.length; j++) {
                buttons[j].disabled = false;
            }
        }
    }

    function showUnconfirmedDue() {
        var lines = document.querySelectorAll('[' + UNCONFIRMED_AT + ']');

        for (var i = 0; i < lines.length; i++) {
            var at = Date.parse(lines[i].getAttribute(UNCONFIRMED_AT) || '');
            if (!isNaN(at) && at > new Date().getTime()) {
                continue;
            }
            lines[i].removeAttribute(UNCONFIRMED_AT);
            lines[i].style.display = '';
        }
    }

    // The endpoint said the template is no longer unresolved: every waiting
    // element takes the new moment (60 seconds after the send, if Meta
    // accepted it moments ago), or is released now.
    function answered(note, pending) {
        var at = pending && pending.available_at ? pending.available_at : RELEASED;

        note.removeAttribute(PENDING_CHECK);

        var elements = document.querySelectorAll('[' + AVAILABLE_AT + ']');
        for (var i = 0; i < elements.length; i++) {
            elements[i].setAttribute(AVAILABLE_AT, at);
        }

        var lines = document.querySelectorAll('[' + UNCONFIRMED_AT + ']');
        for (var j = 0; j < lines.length; j++) {
            lines[j].parentNode.removeChild(lines[j]);
        }

        releaseDue();
    }

    var checking = false;

    function checkPending() {
        var note = document.querySelector('[' + PENDING_CHECK + '][' + AVAILABLE_AT + ']');

        if (checking || !note || !waiting(note)) {
            return;
        }
        checking = true;

        // Every way a request can end gives the next check its turn: an
        // answer, a timeout, a network error or an abort. Setting the flag
        // twice is harmless.
        function done() {
            checking = false;
        }

        var request = new XMLHttpRequest();
        request.open('GET', note.getAttribute(PENDING_CHECK), true);
        request.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        request.timeout = CHECK_TIMEOUT;
        request.ontimeout = done;
        request.onerror = done;
        request.onabort = done;
        request.onreadystatechange = function () {
            if (request.readyState !== 4) {
                return;
            }
            done();
            if (request.status !== 200) {
                return;
            }

            var data = null;
            try {
                data = JSON.parse(request.responseText);
            } catch (e) {
                return;
            }
            if (!data || typeof data !== 'object' || !('pending' in data)) {
                return;
            }
            if (data.pending && data.pending.unresolved) {
                return;
            }
            answered(note, data.pending);
        };
        try {
            request.send();
        } catch (e) {
            done();
        }
    }

    var ticks = 0;

    setInterval(function () {
        releaseDue();
        showUnconfirmedDue();

        ticks++;
        if (ticks % CHECK_EVERY === 0) {
            checkPending();
        }
    }, 1000);

    document.addEventListener('submit', function (event) {
        var form = event.target;

        if (!form || !form.hasAttribute || !form.hasAttribute('data-metawhatsapp-send-once')) {
            return;
        }

        if (form.hasAttribute(AVAILABLE_AT) && waiting(form)) {
            event.preventDefault();
            return;
        }

        if (form.getAttribute('data-metawhatsapp-sent')) {
            event.preventDefault();
            return;
        }

        form.setAttribute('data-metawhatsapp-sent', '1');
        var forms = document.querySelectorAll('form[data-metawhatsapp-send-once]');
        for (var i = 0; i < forms.length; i++) {
            forms[i].setAttribute('data-metawhatsapp-sent', '1');
        }
        // After the event has finished: disabling a button during its own
        // click can stop the browser from submitting the form at all.
        setTimeout(function () {
            for (var i = 0; i < forms.length; i++) {
                var buttons = forms[i].querySelectorAll('button[type=submit]');
                for (var j = 0; j < buttons.length; j++) {
                    buttons[j].disabled = true;
                }
            }
        }, 0);
    });

    // Back-forward cache: the page comes back exactly as it was left, with
    // the button still disabled and the form still marked. Nothing was sent
    // from this copy of the page any more, so give the agent the button back.
    // The server-side guard still refuses a second template while one is pending.
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) {
            return;
        }

        var forms = document.querySelectorAll('form[data-metawhatsapp-send-once]');
        for (var i = 0; i < forms.length; i++) {
            forms[i].removeAttribute('data-metawhatsapp-sent');

            // A template still pending keeps its buttons until releaseDue().
            if (forms[i].hasAttribute(AVAILABLE_AT) && waiting(forms[i])) {
                continue;
            }

            var buttons = forms[i].querySelectorAll('button[type=submit]');
            for (var j = 0; j < buttons.length; j++) {
                buttons[j].disabled = false;
            }
        }
    });
})();
