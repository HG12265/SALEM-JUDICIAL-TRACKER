/**
 * JUDICIAL TRACK — Core Interface Interactions
 * Handles responsive mobile navigation, active section state,
 * and the Phase 01 staff login informational dialog.
 */
(function () {
    'use strict';

    function initNavigation() {
        var toggleButton = document.getElementById('nav-toggle');
        var navMenu = document.getElementById('primary-navigation');
        var siteHeader = document.querySelector('.site-header');

        if (!toggleButton || !navMenu) {
            return {
                closeMenu: function () {}
            };
        }

        function setMenuOpen(isOpen) {
            navMenu.classList.toggle('is-open', isOpen);
            toggleButton.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        }

        function closeMenu(returnFocus) {
            var wasOpen = navMenu.classList.contains('is-open');
            setMenuOpen(false);
            if (wasOpen && returnFocus) {
                toggleButton.focus();
            }
        }

        toggleButton.addEventListener('click', function () {
            var isExpanded = toggleButton.getAttribute('aria-expanded') === 'true';
            setMenuOpen(!isExpanded);
        });

        var navLinks = navMenu.querySelectorAll('.nav-link');
        navLinks.forEach(function (link) {
            link.addEventListener('click', function () {
                closeMenu(false);
            });
        });

        document.addEventListener('click', function (event) {
            if (!navMenu.classList.contains('is-open')) {
                return;
            }
            if (siteHeader && !siteHeader.contains(event.target)) {
                closeMenu(false);
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && navMenu.classList.contains('is-open')) {
                var openDialog = document.querySelector('.modal-backdrop:not([hidden])');
                if (!openDialog) {
                    closeMenu(true);
                }
            }
        });

        var desktopQuery = window.matchMedia('(min-width: 769px)');
        if (typeof desktopQuery.addEventListener === 'function') {
            desktopQuery.addEventListener('change', function (event) {
                if (event.matches) {
                    closeMenu(false);
                }
            });
        }

        return {
            closeMenu: closeMenu
        };
    }

    function initActiveNavTracking() {
        var homeLink = document.querySelector('.nav-link[href="#home"]');
        var overviewLink = document.querySelector('.nav-link[href="#system-overview"]');
        var overviewSection = document.getElementById('system-overview');

        if (!homeLink || !overviewLink || !overviewSection) {
            return;
        }

        function setActiveLink(activeKey) {
            var isOverview = activeKey === 'overview';
            homeLink.classList.toggle('is-active', !isOverview);
            overviewLink.classList.toggle('is-active', isOverview);

            if (isOverview) {
                homeLink.removeAttribute('aria-current');
                overviewLink.setAttribute('aria-current', 'page');
            } else {
                overviewLink.removeAttribute('aria-current');
                homeLink.setAttribute('aria-current', 'page');
            }
        }

        homeLink.addEventListener('click', function () {
            setActiveLink('home');
        });

        overviewLink.addEventListener('click', function () {
            setActiveLink('overview');
        });

        if (window.location.hash === '#system-overview') {
            setActiveLink('overview');
        }

        if ('IntersectionObserver' in window) {
            var observer = new IntersectionObserver(
                function (entries) {
                    entries.forEach(function (entry) {
                        if (entry.isIntersecting) {
                            setActiveLink('overview');
                        } else if (window.scrollY < overviewSection.offsetTop - 160) {
                            setActiveLink('home');
                        }
                    });
                },
                {
                    rootMargin: '-25% 0px -55% 0px',
                    threshold: 0
                }
            );
            observer.observe(overviewSection);
        }
    }

    function initStaffPortalDialog(navController) {
        var dialog = document.getElementById('staff-portal-dialog');
        var triggers = document.querySelectorAll('[data-staff-portal-trigger]');
        var pageShell = document.getElementById('page-shell');

        if (!dialog || triggers.length === 0) {
            return;
        }

        var closeButtons = dialog.querySelectorAll('[data-dialog-close]');
        var lastFocusedElement = null;

        function getFocusableElements() {
            return Array.prototype.slice.call(
                dialog.querySelectorAll(
                    'a[href], button:not([disabled]), textarea:not([disabled]), input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])'
                )
            );
        }

        function openDialog(triggerElement) {
            if (navController && typeof navController.closeMenu === 'function') {
                navController.closeMenu(false);
            }

            lastFocusedElement = triggerElement || document.activeElement;
            dialog.hidden = false;
            document.body.style.overflow = 'hidden';

            if (pageShell) {
                pageShell.setAttribute('aria-hidden', 'true');
                if ('inert' in pageShell) {
                    pageShell.inert = true;
                }
            }

            var focusable = getFocusableElements();
            var primaryClose = dialog.querySelector('.modal-panel__footer [data-dialog-close]') || focusable[0];
            if (primaryClose) {
                primaryClose.focus();
            }
        }

        function closeDialog() {
            if (dialog.hidden) {
                return;
            }

            dialog.hidden = true;
            document.body.style.overflow = '';

            if (pageShell) {
                pageShell.removeAttribute('aria-hidden');
                if ('inert' in pageShell) {
                    pageShell.inert = false;
                }
            }

            if (lastFocusedElement && typeof lastFocusedElement.focus === 'function') {
                lastFocusedElement.focus();
            }
            lastFocusedElement = null;
        }

        triggers.forEach(function (trigger) {
            trigger.addEventListener('click', function () {
                openDialog(trigger);
            });
        });

        closeButtons.forEach(function (button) {
            button.addEventListener('click', function () {
                closeDialog();
            });
        });

        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) {
                closeDialog();
            }
        });

        document.addEventListener('keydown', function (event) {
            if (dialog.hidden) {
                return;
            }

            if (event.key === 'Escape') {
                event.preventDefault();
                closeDialog();
                return;
            }

            if (event.key === 'Tab') {
                var focusable = getFocusableElements();
                if (focusable.length === 0) {
                    return;
                }

                var firstElement = focusable[0];
                var lastElement = focusable[focusable.length - 1];

                if (event.shiftKey && document.activeElement === firstElement) {
                    event.preventDefault();
                    lastElement.focus();
                } else if (!event.shiftKey && document.activeElement === lastElement) {
                    event.preventDefault();
                    firstElement.focus();
                }
            }
        });
    }

    function init() {
        var navController = initNavigation();
        initActiveNavTracking();
        initStaffPortalDialog(navController);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
