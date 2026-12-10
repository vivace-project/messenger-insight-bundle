/*
 * Messenger Insight: one coordinating Stimulus controller for the live areas of the backend and a small copy controller
 * for JSON blocks, registered on the theme's Stimulus application (window.vivaceApplication / window.stimulus of
 * vivace-project/adminlte-theme-bundle). No build step;
 * loaded after the theme's script through vivace_admin.assets.extra_javascripts.
 *
 * Every live area is a target with data-url (a server-rendered fragment with Cache-Control no-store and its own role
 * check) and data-interval (seconds, 0 = manual only):
 *  - at most one request per URL at a time (no parallel identical request);
 *  - automatic refresh pauses while the browser tab is hidden and when the user pauses it;
 *  - on an error, a redirect (e.g. an expired session) or a non-HTML answer the last state stays; the state indicator
 *    of the area turns into a warning (no extra elements, the layout stays stable);
 *  - an area that contains the focus or a checked selection is not replaced (the user's selection stays);
 *  - every area can be refreshed manually, all areas at once with refreshAll.
 */
(function () {
    'use strict';
    var application = window.vivaceApplication;
    var stimulus = window.stimulus;
    if (!application || !stimulus || !stimulus.Controller) {
        return;
    }

    class RefreshController extends stimulus.Controller {
        static targets = ['fragment', 'toggle'];

        connect() {
            this.paused = false;
            this.inflight = new Map();
            this.timers = new Map();
            this.due = new Set();
            this.onVisibility = this.visibility.bind(this);
            document.addEventListener('visibilitychange', this.onVisibility);
            this.fragmentTargets.forEach((element) => this.schedule(element));
            this.element.setAttribute('data-messenger-insight-connected', 'true');
        }

        disconnect() {
            document.removeEventListener('visibilitychange', this.onVisibility);
            this.timers.forEach((timer) => clearTimeout(timer));
            this.timers.clear();
            this.inflight.forEach((entry) => entry.controller.abort());
            this.inflight.clear();
        }

        fragmentTargetConnected(element) {
            if (this.timers) {
                this.schedule(element);
            }
        }

        fragmentTargetDisconnected(element) {
            if (this.timers && this.timers.has(element)) {
                clearTimeout(this.timers.get(element));
                this.timers.delete(element);
            }
        }

        schedule(element) {
            var seconds = parseInt(element.dataset.interval || '0', 10);
            if (this.timers.has(element)) {
                clearTimeout(this.timers.get(element));
            }
            if (!(seconds > 0)) {
                return;
            }
            this.timers.set(element, setTimeout(() => this.tick(element), seconds * 1000));
        }

        tick(element) {
            if (this.paused || document.hidden) {
                this.due.add(element); // refreshed as soon as the tab is visible again or the user resumes
                return;
            }
            this.load(element).finally(() => this.schedule(element));
        }

        visibility() {
            if (document.hidden || this.paused) {
                return;
            }
            this.resumeDue();
        }

        resumeDue() {
            var due = Array.from(this.due);
            this.due.clear();
            due.forEach((element) => this.load(element).finally(() => this.schedule(element)));
        }

        refresh(event) {
            var element = event.currentTarget.closest('[data-vivace-messenger-insight-refresh-target~="fragment"]');
            if (element) {
                this.load(element, true).finally(() => this.schedule(element));
            }
        }

        refreshAll() {
            this.fragmentTargets.forEach((element) => this.load(element, true).finally(() => this.schedule(element)));
        }

        toggle() {
            this.paused = !this.paused;
            this.toggleTargets.forEach((button) => {
                button.setAttribute('aria-pressed', this.paused ? 'true' : 'false');
                button.classList.toggle('btn-outline-secondary', !this.paused);
                button.classList.toggle('btn-warning', this.paused);
                var pause = button.querySelector('[data-mi-label-pause]');
                var resume = button.querySelector('[data-mi-label-resume]');
                var icon = button.querySelector('i');
                if (pause && resume) {
                    pause.classList.toggle('d-none', this.paused);
                    resume.classList.toggle('d-none', !this.paused);
                }
                if (icon) {
                    icon.classList.toggle('fa-pause', !this.paused);
                    icon.classList.toggle('fa-play', this.paused);
                }
            });
            if (!this.paused) {
                this.resumeDue();
            }
        }

        busy(content) {
            if (!content) {
                return false;
            }
            var active = document.activeElement;
            return (active && active !== document.body && content.contains(active)) || null !== content.querySelector('input:checked, select:focus, textarea:focus');
        }

        load(element, manual) {
            var url = element.dataset.url;
            if (!url) {
                return Promise.resolve();
            }
            if (this.inflight.has(url)) {
                return this.inflight.get(url).promise;
            }
            var content = element.querySelector('[data-mi-content]') || element;
            if (!manual && this.busy(content)) {
                return Promise.resolve();
            }
            var controller = new AbortController();
            var promise = fetch(url, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'follow',
                signal: controller.signal,
                headers: {'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest'},
            }).then((response) => {
                var type = response.headers.get('Content-Type') || '';
                if (!response.ok || response.redirected || type.indexOf('text/html') !== 0) {
                    throw new Error('fragment');
                }
                return response.text();
            }).then((html) => {
                if (!manual && this.busy(content)) {
                    return;
                }
                content.innerHTML = html;
                this.mark(element, false);
            }).catch((error) => {
                if (!(error && error.name === 'AbortError')) {
                    this.mark(element, true);
                }
            }).finally(() => {
                this.inflight.delete(url);
            });
            this.inflight.set(url, {promise: promise, controller: controller});
            return promise;
        }

        // the one state indicator of the area: time of the data from the fragment's meta element; a failed refresh
        // keeps the last state and turns the same indicator into a warning (no extra elements, stable layout)
        mark(element, failed) {
            var indicator = element.querySelector('[data-mi-indicator]');
            if (!indicator) {
                return;
            }
            var icon = indicator.querySelector('[data-mi-icon]');
            var time = indicator.querySelector('[data-mi-time]');
            var hidden = indicator.querySelector('[data-mi-state-text]');
            var state = 'fresh';
            var title = indicator.getAttribute('title') || '';
            if (failed) {
                state = 'failed';
                title = (element.dataset.miFailedTitle || '') + (time ? ' (' + time.textContent + ')' : '');
            } else {
                var meta = element.querySelector('[data-mi-meta]');
                if (meta) {
                    state = meta.dataset.miState || 'fresh';
                    title = meta.dataset.miTitle || title;
                    if (time && meta.dataset.miTime) {
                        time.textContent = meta.dataset.miTime;
                    }
                }
            }
            var warn = state !== 'fresh';
            indicator.classList.toggle('text-body-secondary', !warn);
            indicator.classList.toggle('text-warning-emphasis', warn);
            indicator.setAttribute('title', title);
            if (hidden) {
                hidden.textContent = warn ? title : '';
            }
            if (icon) {
                icon.classList.toggle('fa-clock', !warn);
                icon.classList.toggle('fa-clock-rotate-left', warn && !failed);
                icon.classList.toggle('fa-triangle-exclamation', !!failed);
            }
            element.toggleAttribute('data-mi-failed', !!failed);
        }
    }

    /**
     * Copies the text of a JSON block (payload, audit details) to the clipboard; the button shows the outcome for a
     * moment. Without the clipboard API (no secure context) the button stays inactive: the text remains selectable.
     */
    class CopyController extends stimulus.Controller {
        static targets = ['source', 'button'];

        connect() {
            if (!navigator.clipboard || !window.isSecureContext) {
                this.buttonTargets.forEach(function (button) { button.disabled = true; });
            }
        }

        copy() {
            var button = this.hasButtonTarget ? this.buttonTarget : null;
            var icon = button ? button.querySelector('i') : null;
            var mark = function (ok) {
                if (!icon) {
                    return;
                }
                icon.classList.toggle('fa-copy', false);
                icon.classList.toggle(ok ? 'fa-check' : 'fa-triangle-exclamation', true);
                setTimeout(function () {
                    icon.classList.remove('fa-check', 'fa-triangle-exclamation');
                    icon.classList.add('fa-copy');
                }, 1500);
            };
            navigator.clipboard.writeText(this.sourceTarget.textContent).then(function () { mark(true); }, function () { mark(false); });
        }
    }

    application.register('vivace-messenger-insight-refresh', RefreshController);
    application.register('vivace-messenger-insight-copy', CopyController);
})();
