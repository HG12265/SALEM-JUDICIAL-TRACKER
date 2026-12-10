/**
 * JUDICIAL TRACK — Authentication UI Enhancements
 * Handles accessible password visibility toggles without storing secrets in browser storage.
 */
(function () {
    'use strict';

    function initPasswordToggles() {
        var toggles = document.querySelectorAll('[data-password-toggle]');
        toggles.forEach(function (button) {
            var targetId = button.getAttribute('data-target');
            var input = targetId ? document.getElementById(targetId) : null;
            if (!input) {
                return;
            }

            button.addEventListener('click', function () {
                var isVisible = input.type === 'text';
                input.type = isVisible ? 'password' : 'text';
                button.setAttribute('aria-pressed', isVisible ? 'false' : 'true');
                button.setAttribute('aria-label', isVisible ? 'Show password' : 'Hide password');
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initPasswordToggles);
    } else {
        initPasswordToggles();
    }
})();
