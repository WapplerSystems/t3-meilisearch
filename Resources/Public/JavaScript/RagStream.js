/**
 * EventSource client for the ws_meilisearch RAG streaming endpoint.
 * Vanilla JS, no framework, no build step.
 *
 * Turns the GET-only PRG RAG plugin into an AJAX chat: it intercepts the
 * form submit and appends each Q&A as a streamed turn to the
 * [data-rag-thread] transcript — same markup as the server-rendered
 * history (Partials/Rag/Thread.html) — without reloading the page.
 * The answer streams token-by-token; sources and decision-support
 * suggestions render inside that turn. Without JS the plugin still works
 * as a normal synchronous round-trip (Ask.html).
 *
 * Wiring (Templates/Rag/Form.html):
 *   <div data-ws-meilisearch-rag-stream data-endpoint="…"
 *        data-label-you data-label-assistant data-label-sources data-label-suggestions>
 *     <form data-rag-form> … name="tx_wsmeilisearch_rag[q]" … </form>
 *     <ol data-rag-thread> … server history … </ol>
 *   </div>
 *
 * Frame order from the server: sources → token* → fallback? → done →
 * suggestions? → end. The optional `fallback` frame carries the "ask a human"
 * contact card and always precedes the terminal frame, because the terminal
 * frames that are not `done` close the stream — so it is stashed on the turn
 * and rendered by stopStreaming(), which every finishing path runs through.
 * We finalize the answer on `done` but only close the stream on `end`
 * (with a safety timeout), so the suggestions frame — generated after the
 * answer — still arrives without EventSource auto-reconnecting.
 *
 * The SSE request carries cookies (withCredentials), so an existing
 * fe_typo_user session reaches the server and its conversation is used.
 * Measured caveat: the streaming endpoint flushes its own headers and answers
 * with a NullResponse, so TYPO3 can no longer append a Set-Cookie — a session
 * created by a streamed question is written on the server and never claimed by
 * the browser. Multi-turn memory therefore only works when the session came
 * from somewhere else (a normal page request).
 */
(function () {
    'use strict';

    // Attempts per question, the first one included. Two retries cover a
    // worker recycling or a pool restart without keeping a visitor waiting on
    // a server that is genuinely down.
    const MAX_STREAM_ATTEMPTS = 3;
    // Grows with the attempt: 0.8s, then 1.6s.
    const STREAM_RETRY_DELAY = 800;
    // sessionStorage: the question whose answer is still being written. A page
    // change mid-answer no longer stops it on the server; the next page finds
    // it here and waits for the stored answer (LINEAR 25.11.2026).
    const KEY_PENDING = 'wsms-rag-pending';
    // How long the next page waits for that answer, and how often it looks.
    const PENDING_MAX_AGE = 120000;
    const PENDING_POLL = 2500;
    // Set while the page unloads: a stream cut by the navigation is no error
    // to show and no reason to retry.
    let leaving = false;
    window.addEventListener('pagehide', function () { leaving = true; });
    window.addEventListener('pageshow', function () { leaving = false; });

    function init(root) {
        // Idempotency: boot() runs on DOMContentLoaded and the chat widget
        // also calls the exported init on injected markup — never wire twice.
        if (root.dataset.wsmsStreamInit === '1') {
            return;
        }
        root.dataset.wsmsStreamInit = '1';

        const endpoint = root.dataset.endpoint || '/_ws_meilisearch/rag/stream';
        const form = root.querySelector('[data-rag-form]');
        const thread = root.querySelector('[data-rag-thread]');
        if (!form || !thread) {
            return;
        }
        const labels = {
            you: root.dataset.labelYou || 'You',
            assistant: root.dataset.labelAssistant || 'Assistant',
            suggestions: root.dataset.labelSuggestions || '',
            loading: root.dataset.labelLoading || 'Generating answer…',
            // Spinner text per `status` frame; missing ones keep the spinner as it is.
            phases: {
                searching: root.dataset.labelPhaseSearching || '',
                writing: root.dataset.labelPhaseWriting || '',
                checking: root.dataset.labelPhaseChecking || ''
            },
            interrupted: root.dataset.labelInterrupted || 'Connection to the server was interrupted.',
            // Terminal-state wording, same rag.status.* labels the synchronous
            // template uses. The English defaults are not decoration: HTML
            // cached before this shell grew the attributes carries none of
            // them, and an empty label would leave the turn blank.
            statusNoContext: root.dataset.labelStatusNoContext || 'No matching documents found.',
            statusDisabled: root.dataset.labelStatusDisabled || 'RAG is not configured for this site.',
            statusFailed: root.dataset.labelStatusFailed || 'Sorry, something went wrong: %s',
            feedbackQuestion: root.dataset.labelFeedbackQuestion || 'Was this helpful?',
            feedbackUp: root.dataset.labelFeedbackUp || 'Yes, helpful',
            feedbackDown: root.dataset.labelFeedbackDown || 'No, not helpful',
            feedbackThanks: root.dataset.labelFeedbackThanks || 'Thank you for your feedback.',
            feedbackSupport: root.dataset.labelFeedbackSupport || 'Contact support',
            feedbackReasons: root.dataset.labelFeedbackReasons || 'What was wrong? (optional)',
            feedbackComment: root.dataset.labelFeedbackComment || 'What did you expect instead? (optional)',
            feedbackCommentHint: root.dataset.labelFeedbackCommentHint || 'Please do not enter any personal data.',
            feedbackSend: root.dataset.labelFeedbackSend || 'Send feedback',
            feedbackSupportText: root.dataset.labelFeedbackSupportText || 'Our support team will be glad to help you.',
            stop: root.dataset.labelStop || 'Stop answer',
            finishing: root.dataset.labelFinishing || root.dataset.labelLoading || 'Generating answer…',
            newWindow: root.dataset.labelNewWindow || 'opens in a new tab'
        };
        const cancelEndpoint = root.dataset.cancelEndpoint || endpoint.replace(/\/stream$/, '/cancel');
        // Thumbs under each answer (meilisearch.rag.feedback.enabled): the
        // endpoint is empty when the feature is off.
        const feedback = {
            endpoint: root.dataset.feedbackEndpoint || '',
            supportUrl: root.dataset.feedbackSupportUrl || '',
            conversationParameter: root.dataset.feedbackConversationParameter || '',
            // Asked after "not helpful" (meilisearch.rag.feedback.reasons /
            // commentMaxLength); both empty: the support card follows directly.
            reasons: parseReasons(root.dataset.feedbackReasons),
            commentMaxLength: parseInt(root.dataset.feedbackCommentMaxLength || '0', 10) || 0
        };
        const inputEl = form.querySelector('input[name="tx_wsmeilisearch_rag[q]"], input[name="q"]');
        const submitBtn = form.querySelector('[data-ws-meilisearch-rag-submit], button[type="submit"]');
        let submitOriginal = submitBtn ? submitBtn.innerHTML : '';
        let submitLabel = submitBtn ? (submitBtn.getAttribute('aria-label') || '') : '';
        let currentStream = null;
        // The turn being answered: the stop button needs its key and question.
        let currentTurn = null;

        // While searching and writing, the send button is the stop button
        // (LINEAR 25.11.2026). Busy ends with the answer text; the trailing
        // suggestions are no reason to keep it.
        function setBusy(busy) {
            root.dataset.ragBusy = busy ? '1' : '';
            if (!submitBtn) return;
            if (busy) {
                if (submitBtn.dataset.ragStop !== '1') {
                    submitOriginal = submitBtn.innerHTML;
                    submitLabel = submitBtn.getAttribute('aria-label') || '';
                }
                submitBtn.dataset.ragStop = '1';
                submitBtn.disabled = false;
                submitBtn.setAttribute('aria-busy', 'true');
                submitBtn.setAttribute('aria-label', labels.stop);
                submitBtn.title = labels.stop;
                submitBtn.classList.add('ws-meilisearch-rag-stop');
                submitBtn.innerHTML = submitBtn.querySelector('svg') || submitOriginal.indexOf('<svg') !== -1
                    ? STOP_ICON
                    : escapeText(labels.stop);
            } else {
                if (submitBtn.dataset.ragStop !== '1') return;
                delete submitBtn.dataset.ragStop;
                submitBtn.disabled = false;
                submitBtn.removeAttribute('aria-busy');
                submitBtn.classList.remove('ws-meilisearch-rag-stop');
                if (submitLabel) {
                    submitBtn.setAttribute('aria-label', submitLabel);
                    submitBtn.title = submitLabel;
                } else {
                    submitBtn.removeAttribute('aria-label');
                    submitBtn.removeAttribute('title');
                }
                submitBtn.innerHTML = submitOriginal;
            }
        }

        // Stop button / Esc: tell the server to end the model call, drop the
        // half answer and put the question back for editing. The cancel goes
        // out before the stream closes — a stream that merely loses its
        // connection is finished on the server, by design.
        function stop() {
            if (root.dataset.ragBusy !== '1' || !currentTurn) return;
            const turn = currentTurn;
            if (turn.key) {
                try {
                    fetch(cancelEndpoint, {
                        method: 'POST',
                        credentials: 'include',
                        keepalive: true,
                        body: new URLSearchParams({ turn: turn.key })
                    }).catch(function () { /* best effort */ });
                } catch (_) { /* ignore */ }
            }
            if (currentStream) { currentStream.close(); currentStream = null; }
            currentTurn = null;
            pending(null);
            setBusy(false);
            const li = turn.answerEl.closest('.ws-meilisearch-rag-turn');
            if (li) li.remove();
            lastAsked = { q: '', at: 0 };
            if (inputEl) {
                inputEl.value = turn.question;
                inputEl.focus();
            }
        }
        root.addEventListener('wsms:rag-stop', stop);
        // Directly on the button: a submit event is not guaranteed (another
        // script on the page may swallow the click of a busy form).
        if (submitBtn) {
            submitBtn.addEventListener('click', function (e) {
                if (root.dataset.ragBusy !== '1') return;
                e.preventDefault();
                e.stopPropagation();
                stop();
            });
        }
        root.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && root.dataset.ragBusy === '1') {
                e.preventDefault();
                // The widget closes its panel on Esc; while an answer runs,
                // Esc means stop.
                e.stopPropagation();
                stop();
            }
        });

        function pending(q) {
            try {
                if (q) {
                    window.sessionStorage.setItem(KEY_PENDING, JSON.stringify({ q: q, at: Date.now() }));
                } else {
                    window.sessionStorage.removeItem(KEY_PENDING);
                }
            } catch (_) { /* storage blocked: the page change just loses the wait */ }
        }

        function readQuestion() {
            if (inputEl) return inputEl.value.trim();
            return (new FormData(form).get('q') || '').toString().trim();
        }

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            // Enter in the input while an answer runs does nothing rather
            // than stopping by accident; the button itself stops (above).
            if (root.dataset.ragBusy === '1') {
                return;
            }
            const q = readQuestion();
            if (q === '') return;
            askAgain(q);
        });

        // followup / refine suggestions re-ask through the stream; recommend
        // suggestions are plain links handled by the browser. Delegated on the
        // transcript so it covers every appended turn.
        thread.addEventListener('click', function (e) {
            const btn = e.target.closest('[data-suggestion-value]');
            if (!btn) return;
            e.preventDefault();
            const value = btn.getAttribute('data-suggestion-value') || '';
            if (value === '') return;
            askAgain(value);
        });

        // Reset link: when the chat is embedded inline (no iframe) a normal
        // navigation would yank the whole host page away. Intercept it — clear
        // the transcript and fire the reset URL in the background to drop the
        // server-side conversation session.
        function reset(href) {
            if (currentStream) { currentStream.close(); currentStream = null; setBusy(false); }
            currentTurn = null;
            pending(null);
            stopWaiting();
            if (href) {
                fetch(href, { credentials: 'include' }).catch(function () { /* best effort */ });
            }
            thread.innerHTML = '';
            if (inputEl) { inputEl.value = ''; inputEl.focus(); }
        }
        root.addEventListener('click', function (e) {
            const link = e.target.closest('[data-rag-reset]');
            if (!link) return;
            e.preventDefault();
            reset(link.getAttribute('href') || '');
        });
        // "New conversation" from outside the shell (the chat widget's head).
        // The reset URL comes from the shell itself: the link above is only
        // rendered once the server knows a conversation, a streamed one it
        // never learns about.
        root.addEventListener('wsms:rag-reset', function () {
            reset(root.dataset.resetUrl || '');
        });
        // Ask from outside the shell (the widget's example questions).
        root.addEventListener('wsms:rag-ask', function (e) {
            const q = e.detail && e.detail.question ? String(e.detail.question).trim() : '';
            if (q === '') return;
            askAgain(q);
        });

        // Thumbs under the answers of a reloaded transcript (Thread.html):
        // the same row as under a streamed answer, keyed by the stored turn.
        function wireStoredTurns(scope) {
            scope.querySelectorAll('[data-rag-feedback-key]').forEach(function (slot) {
                renderFeedback({
                    feedbackEl: slot,
                    key: slot.getAttribute('data-rag-feedback-key') || '',
                    conversation: slot.getAttribute('data-rag-feedback-conversation') || ''
                });
            });
            markLinks(scope);
        }
        wireStoredTurns(root);
        // Every link that turns up in an answer: own pages in this tab (the
        // conversation comes along), other sites in a new one, marked.
        new MutationObserver(function (records) {
            records.forEach(function (r) {
                r.addedNodes.forEach(function (n) { if (n.nodeType === 1) markLinks(n); });
            });
        }).observe(thread, { childList: true, subtree: true });

        function markLinks(scope) {
            const links = scope.tagName === 'A' ? [scope] : scope.querySelectorAll('a[href]');
            Array.prototype.forEach.call(links, function (a) {
                if (a.dataset.ragLinkMarked === '1' || a.hasAttribute('data-rag-reset')) return;
                let url;
                try { url = new URL(a.getAttribute('href'), window.location.href); } catch (_) { return; }
                if (url.protocol !== 'http:' && url.protocol !== 'https:') return;
                a.dataset.ragLinkMarked = '1';
                if (url.host === window.location.host) {
                    a.removeAttribute('target');
                    return;
                }
                a.setAttribute('target', '_blank');
                a.setAttribute('rel', 'noopener');
                a.classList.add('ws-meilisearch-rag-external');
                const hint = document.createElement('span');
                hint.className = 'visually-hidden ws-meilisearch-rag-external__hint';
                hint.textContent = ' (' + labels.newWindow + ')';
                a.appendChild(hint);
            });
        }

        // --- An answer still being written when the last page was left ----
        // The server finishes and stores it; this page shows a turn with the
        // spinner and fetches the transcript again until the answer is there.
        let waitTimer = null;
        function stopWaiting() {
            if (waitTimer) { clearTimeout(waitTimer); waitTimer = null; }
            const ph = thread.querySelector('[data-rag-pending]');
            if (ph) ph.remove();
        }
        function lastQuestion(scope) {
            const items = scope.querySelectorAll('.ws-meilisearch-rag-turn__question .card-text');
            return items.length ? items[items.length - 1].textContent.trim() : '';
        }
        function resumePending() {
            let p = null;
            try { p = JSON.parse(window.sessionStorage.getItem(KEY_PENDING) || 'null'); } catch (_) { p = null; }
            if (!p || !p.q || Date.now() - (p.at || 0) > PENDING_MAX_AGE) { pending(null); return; }
            if (lastQuestion(thread) === String(p.q).trim()) { pending(null); return; }
            const refreshUrl = root.dataset.refreshUrl || '';
            if (refreshUrl === '') { pending(null); return; }
            const placeholder = appendTurn(String(p.q));
            const li = placeholder.answerEl.closest('.ws-meilisearch-rag-turn');
            li.setAttribute('data-rag-pending', '1');
            const label = placeholder.spinnerEl.querySelector('.ws-meilisearch-rag-spinner__label');
            if (label) label.textContent = labels.finishing;
            function poll() {
                waitTimer = null;
                fetch(refreshUrl, { credentials: 'include', headers: { 'X-Requested-With': 'fetch' } })
                    .then(function (r) { return r.ok ? r.text() : Promise.reject(new Error(String(r.status))); })
                    .then(function (html) {
                        if (!li.isConnected) return;
                        const doc = new DOMParser().parseFromString(html, 'text/html');
                        const fresh = doc.querySelector('[data-rag-thread]');
                        if (fresh && lastQuestion(fresh) === String(p.q).trim()) {
                            thread.innerHTML = fresh.innerHTML;
                            wireStoredTurns(thread);
                            pending(null);
                            return;
                        }
                        again();
                    })
                    .catch(again);
            }
            function again() {
                if (!li.isConnected) return;
                if (Date.now() - (p.at || 0) > PENDING_MAX_AGE) {
                    stopStreaming(placeholder);
                    placeholder.answerEl.textContent = labels.interrupted;
                    li.removeAttribute('data-rag-pending');
                    pending(null);
                    return;
                }
                waitTimer = setTimeout(poll, PENDING_POLL);
            }
            poll();
        }

        // "Was this helpful?" row under a finished answer. Needs the key from
        // the `turn` frame; without it (feature off, old server) nothing is
        // drawn.
        function renderFeedback(turn) {
            if (!turn.feedbackEl || !feedback.endpoint || !turn.key) return;
            let support = '';
            let supportHref = '';
            if (feedback.supportUrl) {
                supportHref = feedback.supportUrl;
                if (feedback.conversationParameter && turn.conversation) {
                    supportHref += (supportHref.indexOf('?') === -1 ? '?' : '&')
                        + encodeURIComponent(feedback.conversationParameter) + '=' + encodeURIComponent(turn.conversation);
                }
                support = '<a class="ws-meilisearch-rag-feedback__support" href="' + escapeAttr(supportHref) + '">' + escapeText(labels.feedbackSupport) + '</a>';
            }
            turn.feedbackEl.innerHTML =
                '<div class="ws-meilisearch-rag-feedback" data-rag-feedback="' + escapeAttr(turn.key) + '"'
                + ' data-rag-support-href="' + escapeAttr(supportHref) + '">'
                + '<span class="ws-meilisearch-rag-feedback__question">' + escapeText(labels.feedbackQuestion) + '</span>'
                + feedbackButton(1, labels.feedbackUp)
                + feedbackButton(-1, labels.feedbackDown)
                + '<span class="ws-meilisearch-rag-feedback__thanks" role="status"></span>'
                + support
                + '</div>'
                + '<div class="ws-meilisearch-rag-feedback-more" data-rag-feedback-more></div>';
        }

        thread.addEventListener('click', function (e) {
            const btn = e.target.closest('[data-rag-rating]');
            if (!btn) return;
            const row = btn.closest('[data-rag-feedback]');
            if (!row) return;
            const rating = btn.getAttribute('data-rag-rating');
            row.querySelectorAll('[data-rag-rating]').forEach(function (b) {
                b.setAttribute('aria-pressed', b === btn ? 'true' : 'false');
            });
            const more = row.parentNode.querySelector('[data-rag-feedback-more]');
            // The thumb counts at once; reasons and text, if given, follow
            // with a second request that replaces the verdict.
            sendRating(row.getAttribute('data-rag-feedback'), { rating: rating }, 1, function (ok) {
                const thanks = row.querySelector('.ws-meilisearch-rag-feedback__thanks');
                if (thanks && ok) thanks.textContent = labels.feedbackThanks;
            });
            if (!more) return;
            if (rating !== '-1') {
                more.innerHTML = '';
                showRowSupport(row, true);
                return;
            }
            if (feedback.reasons.length || feedback.commentMaxLength > 0) {
                more.innerHTML = feedbackForm(row.getAttribute('data-rag-feedback'));
                const first = more.querySelector('input, textarea');
                if (first) first.focus();
            } else {
                more.innerHTML = supportCard(row.getAttribute('data-rag-support-href'), labels.feedbackSupportText, labels.feedbackSupport);
                showRowSupport(row, false);
            }
        });

        thread.addEventListener('submit', function (e) {
            const formEl = e.target.closest('[data-rag-feedback-form]');
            if (!formEl) return;
            e.preventDefault();
            const more = formEl.closest('[data-rag-feedback-more]');
            const row = more ? more.parentNode.querySelector('[data-rag-feedback]') : null;
            if (!row) return;
            const data = { rating: '-1', reasons: [], comment: '' };
            formEl.querySelectorAll('input[name="reasons[]"]:checked').forEach(function (c) { data.reasons.push(c.value); });
            const text = formEl.querySelector('textarea');
            if (text) data.comment = text.value;
            const sendBtn = formEl.querySelector('button[type="submit"]');
            if (sendBtn) sendBtn.disabled = true;
            sendRating(row.getAttribute('data-rag-feedback'), data, 1, function (ok) {
                if (!ok) {
                    if (sendBtn) sendBtn.disabled = false;
                    return;
                }
                // The thanks already stands next to the thumbs.
                more.innerHTML = supportCard(row.getAttribute('data-rag-support-href'), labels.feedbackSupportText, labels.feedbackSupport);
                showRowSupport(row, false);
            });
        });

        // Reasons (checkboxes) and free text after "not helpful", both optional.
        function feedbackForm(key) {
            const id = 'wsm-fb-' + key;
            let html = '<form class="ws-meilisearch-rag-feedback-form" data-rag-feedback-form>';
            if (feedback.reasons.length) {
                html += '<fieldset class="mb-2"><legend class="ws-meilisearch-rag-feedback-form__legend">' + escapeText(labels.feedbackReasons) + '</legend>';
                feedback.reasons.forEach(function (reason, i) {
                    html += '<div class="form-check">'
                        + '<input class="form-check-input" type="checkbox" name="reasons[]" value="' + escapeAttr(reason.key) + '" id="' + id + '-' + i + '">'
                        + '<label class="form-check-label" for="' + id + '-' + i + '">' + escapeText(reason.label) + '</label>'
                        + '</div>';
                });
                html += '</fieldset>';
            }
            if (feedback.commentMaxLength > 0) {
                html += '<label class="form-label ws-meilisearch-rag-feedback-form__legend" for="' + id + '-text">' + escapeText(labels.feedbackComment) + '</label>'
                    + '<textarea class="form-control form-control-sm" id="' + id + '-text" rows="3" maxlength="' + feedback.commentMaxLength + '" aria-describedby="' + id + '-hint"></textarea>'
                    + '<div class="form-text" id="' + id + '-hint">' + escapeText(labels.feedbackCommentHint) + '</div>';
            }
            html += '<button type="submit" class="btn btn-sm btn-primary mt-2">' + escapeText(labels.feedbackSend) + '</button></form>';
            return html;
        }

        // The protocol row is written when the stream ends, a moment after the
        // answer is on screen; a quick click may beat it (404) and is retried.
        function sendRating(key, data, attempt, done) {
            const body = new URLSearchParams({ turn: key, rating: data.rating });
            (data.reasons || []).forEach(function (r) { body.append('reasons[]', r); });
            if (data.comment) body.append('comment', data.comment);
            fetch(feedback.endpoint, { method: 'POST', credentials: 'include', body: body })
                .then(function (r) {
                    if (r.status === 404 && attempt < 4) {
                        setTimeout(function () { sendRating(key, data, attempt + 1, done); }, 1500 * attempt);
                        return;
                    }
                    done(r.ok);
                })
                .catch(function () { done(false); });
        }

        function appendTurn(question) {
            const li = document.createElement('li');
            li.className = 'ws-meilisearch-rag-turn mb-3';
            li.innerHTML =
                '<div class="card mb-2 ws-meilisearch-rag-turn__question"><div class="card-body py-2">'
                + '<small class="text-muted d-block mb-1 ws-meilisearch-rag-turn__role">' + escapeText(labels.you) + '</small>'
                + '<p class="card-text mb-0">' + escapeText(question) + '</p>'
                + '</div></div>'
                + '<div class="card border-primary ws-meilisearch-rag-turn__answer"><div class="card-body py-2">'
                + '<small class="text-primary d-block mb-1 ws-meilisearch-rag-turn__role">' + escapeText(labels.assistant) + '</small>'
                // The answer is built faded in place with the spinner over it,
                // so the field is never blank while the model is working.
                + '<div class="ws-meilisearch-rag-answer-wrap">'
                + '<div class="card-text mb-0 ws-meilisearch-rag-answer" data-streaming="true" aria-busy="true"></div>'
                + '<div class="ws-meilisearch-rag-spinner" role="status">'
                + '<span class="ws-meilisearch-rag-spinner__label">' + escapeText(labels.loading) + '</span>'
                + '</div>'
                + '</div>'
                + '<div class="ws-meilisearch-rag-suggestions mt-2"></div>'
                + '<div class="ws-meilisearch-rag-fallback-slot"></div>'
                + '<div class="ws-meilisearch-rag-feedback-slot"></div>'
                + '</div></div>';
            thread.appendChild(li);
            li.scrollIntoView({ block: 'nearest' });
            return {
                answerEl: li.querySelector('.ws-meilisearch-rag-answer'),
                spinnerEl: li.querySelector('.ws-meilisearch-rag-spinner'),
                suggestionsEl: li.querySelector('.ws-meilisearch-rag-suggestions'),
                fallbackEl: li.querySelector('.ws-meilisearch-rag-fallback-slot'),
                feedbackEl: li.querySelector('.ws-meilisearch-rag-feedback-slot'),
                // Set by the `turn` frame: the key this answer is rated with.
                key: '',
                conversation: '',
                // Set by the `fallback` frame, rendered by stopStreaming().
                fallback: null,
                question: question
            };
        }

        // One place to end the "still working" state: the fade, the spinner
        // and aria-busy have to be cleared together on every path that
        // finishes a turn — answer, clarification, error or dropped stream.
        function stopStreaming(turn) {
            // The pending mark stays until `end`: the server stores the turn
            // only after the trailing suggestions, so a page left between
            // `done` and `end` still has to wait for it.
            if (turn === currentTurn) {
                currentTurn = null;
            }
            turn.answerEl.dataset.streaming = 'false';
            turn.answerEl.removeAttribute('aria-busy');
            if (turn.spinnerEl) {
                turn.spinnerEl.hidden = true;
            }
            // The contact card belongs to a finished turn, and every path that
            // finishes one — answered, clarified, failed, dropped — comes
            // through here. Rendering it anywhere else would miss a path.
            renderFallback(turn);
        }

        // The same question again within a few seconds is a double click or a
        // second Enter, not a new question: it would close the stream of the
        // first one and answer twice (LINEAR 16.11.2026, two requests 4 s
        // apart). Asked again later, it goes to the server, which answers a
        // word-for-word repeat itself.
        let lastAsked = { q: '', at: 0 };
        function askAgain(q) {
            const key = q.trim().toLowerCase();
            const now = Date.now();
            if (key === lastAsked.q && now - lastAsked.at < 8000) return;
            lastAsked = { q: key, at: now };
            if (currentStream) currentStream.close();
            stopWaiting();
            ask(q);
        }

        function ask(q) {
            const turn = appendTurn(q);
            if (inputEl) inputEl.value = '';
            currentTurn = turn;
            pending(q);
            setBusy(true);
            openStream(q, turn, 1);
        }

        // One attempt at the streamed answer. Split out of ask() so a retry
        // reuses the same turn instead of appending the question again.
        function openStream(q, turn, attempt) {
            // Our own turn key: the stop button can name the stream before
            // the server's `turn` frame arrives. Kept across retries.
            if (!turn.key) turn.key = newTurnKey();
            let source = '';
            try { source = window.sessionStorage.getItem('wsms-chat-source') || ''; } catch (_) { /* storage blocked */ }
            const es = new EventSource(endpoint + '?q=' + encodeURIComponent(q) + '&turn=' + turn.key
                + (source !== '' ? '&source=' + encodeURIComponent(source) : ''), { withCredentials: true });
            currentStream = es;
            let closeTimer = null;
            let acc = '';
            // Whether anything at all arrived on this attempt. Decides between
            // retrying quietly and reporting: a stream that died mid-answer
            // must not be restarted, or the visitor reads the beginning twice.
            let received = false;
            // Every regular end of the stream also ends the wait a page change
            // would start; only a dropped connection keeps it (see onerror).
            function finish(keepPending) {
                if (!keepPending) pending(null);
                if (closeTimer) { clearTimeout(closeTimer); closeTimer = null; }
                es.close();
                currentStream = null;
            }

            es.addEventListener('turn', function (ev) {
                try {
                    const p = JSON.parse(ev.data);
                    turn.key = (p.key || '').toString();
                    turn.conversation = (p.conversation || '').toString();
                } catch (_) { /* ignore */ }
            });

            es.addEventListener('status', function (ev) {
                try {
                    const text = labels.phases[(JSON.parse(ev.data).phase || '').toString()] || '';
                    const label = turn.spinnerEl ? turn.spinnerEl.querySelector('.ws-meilisearch-rag-spinner__label') : null;
                    if (text && label) label.textContent = text;
                } catch (_) { /* ignore */ }
            });

            es.addEventListener('sources', function (ev) {
                try {
                    const p = JSON.parse(ev.data);
                    // Kept for the citation links in the answer text, no
                    // longer rendered as a list: the answer names every source
                    // it used, so a second list below it only cost space.
                    received = true;
                    turn.sources = Array.isArray(p.sources) ? p.sources : [];
                } catch (_) { /* ignore */ }
            });

            es.addEventListener('token', function (ev) {
                try {
                    received = true;
                    acc += JSON.parse(ev.data).text || '';
                    // Hide inline [id=…] citation markers — the sources are
                    // listed separately under the answer.
                    turn.answerEl.textContent = stripCitations(acc, turn.sources);
                    turn.answerEl.scrollIntoView({ block: 'nearest' });
                } catch (_) { /* ignore */ }
            });

            es.addEventListener('done', function (ev) {
                received = true;
                // Finalize the answer now; keep the stream open for the trailing
                // suggestions frame and close on `end` (safety timeout guards
                // against a missing `end` triggering an auto-reconnect).
                stopStreaming(turn);
                setBusy(false);
                try {
                    const p = JSON.parse(ev.data);
                    const finalText = typeof p.answer === 'string' && p.answer !== '' ? p.answer : acc;
                    turn.answerEl.innerHTML = renderAnswerHtml(finalText, turn.sources)
                        + renderNotes(Array.isArray(p.notes) ? p.notes : []);
                    // An off-topic refusal is not an answer to rate.
                    if (p.outOfScope !== true) {
                        renderFeedback(turn);
                    }
                } catch (_) { /* ignore */ }
                closeTimer = setTimeout(finish, 15000);
            });

            es.addEventListener('suggestions', function (ev) {
                try {
                    renderSuggestions(turn.suggestionsEl, JSON.parse(ev.data).suggestions || [], labels.suggestions);
                } catch (_) { /* ignore */ }
            });

            // Arrives before the terminal frame; the card is rendered once the
            // turn is finished, so it never appears above a still-growing answer.
            es.addEventListener('fallback', function (ev) {
                try {
                    const p = JSON.parse(ev.data);
                    if (p.escalation && typeof p.escalation === 'object') {
                        turn.fallback = p.escalation;
                    }
                } catch (_) { /* ignore */ }
            });

            es.addEventListener('end', function () { finish(); });

            // Terminal clarify frame: the assistant asks one question back
            // instead of answering. Render it as the assistant turn (styled as
            // a clarification) and close the stream — no sources/suggestions
            // follow. The user's next message answers it.
            es.addEventListener('clarify', function (ev) {
                received = true;
                stopStreaming(turn);
                setBusy(false);
                var q = '';
                try { q = (JSON.parse(ev.data).question || '').toString(); } catch (_) { /* ignore */ }
                turn.answerEl.innerHTML = renderMarkdownLight(stripCitations(q, turn.sources));
                turn.answerEl.classList.add('ws-meilisearch-rag-answer--clarify');
                // Offer the named alternatives as buttons. They reuse the
                // suggestion markup, so the delegated click handler picks them
                // up and asks with the chosen wording — no extra wiring, and
                // the visitor does not have to retype a product name.
                var optionen = [];
                try { optionen = (JSON.parse(ev.data).options || []); } catch (_) { /* ignore */ }
                if (Array.isArray(optionen) && optionen.length > 1) {
                    // Server-composed pairs: the button reads just the choice,
                    // clicking it asks the original question with the choice
                    // appended, so the topic cannot get lost on the way.
                    renderSuggestions(turn.suggestionsEl, optionen.map(function (o) {
                        return { type: 'clarify', label: (o.label || '').toString(), value: (o.value || '').toString() };
                    }), '');
                }
                finish();
            });

            // Only `failed` carries an error message; the other two frames
            // have no payload, so the event is not passed on.
            es.addEventListener('failed', function (ev) { terminate(labels.statusFailed, ev); });
            es.addEventListener('no_context', function () { terminate(labels.statusNoContext, null); });
            es.addEventListener('disabled', function () { terminate(labels.statusDisabled, null); });

            function terminate(template, ev) {
                finish();
                stopStreaming(turn);
                setBusy(false);
                let error = '';
                if (ev) {
                    try { error = (JSON.parse(ev.data).error || '').toString(); } catch (_) { /* ignore */ }
                }
                // rag.status.failed carries a %s placeholder for the provider
                // error, the other two carry none. An unfilled placeholder must
                // never reach the reader, and neither must the colon in front of
                // it when the frame arrived without a message.
                turn.answerEl.textContent = template.indexOf('%s') === -1
                    ? template
                    : template.replace('%s', error).replace(/\s*:\s*$/, '').trim();
            }

            es.onerror = function () {
                // Leaving the page fires this too; the answer then continues
                // on the server and the next page waits for it.
                finish(true);
                // Nothing arrived: the request never got off the ground. A
                // recycled php-fpm worker, a deploy restarting the pool, a
                // dropped mobile connection all look like this, and all of
                // them succeed on a second attempt. Retry quietly with the
                // spinner still running, instead of handing the visitor an
                // error whose only cure is pressing the button again.
                //
                // The previous handling had this backwards: on a permanent
                // close it returned without even clearing the spinner, and on
                // a transient one it showed the error AND closed the stream,
                // cutting off the browser's own reconnect.
                if (leaving) return;
                if (!received && attempt < MAX_STREAM_ATTEMPTS) {
                    setTimeout(function () {
                        openStream(q, turn, attempt + 1);
                    }, STREAM_RETRY_DELAY * attempt);
                    return;
                }
                if (leaving) return;
                // The pending mark stays: the server finishes the answer
                // anyway, and the next page load picks it up.
                stopStreaming(turn);
                setBusy(false);
                if (turn.answerEl.textContent.trim() === '') {
                    turn.answerEl.textContent = labels.interrupted;
                }
            };
        }

        resumePending();
    }

    // Contact card under a turn the assistant could not ground. Mirrors
    // Partials/Rag/FallbackContact.html — same classes, same order, same
    // "stay invisible when nothing is configured" rule — because the streamed
    // and the server-rendered answer have to look identical to the visitor.
    // No labels needed: the server sends the card fully translated, which is
    // also what lets a RagEscalationEvent listener change any of its texts.
    function renderFallback(turn) {
        if (!turn.fallbackEl) return;
        const card = turn.fallback;
        const actions = card && Array.isArray(card.actions) ? card.actions : [];
        if (!actions.length) {
            turn.fallbackEl.innerHTML = '';
            return;
        }
        // Same markup as Partials/Rag/FallbackContact.html. Texts and hrefs
        // arrive final from EscalationResolver (translated, placeholders
        // substituted, schemes checked) — the client only draws them.
        const items = actions.map(function (a) {
            const type = (a.type || 'link').toString();
            const href = escapeAttr((a.href || '').toString());
            const label = escapeText((a.label || '').toString());
            if (type === 'link') {
                return '<li><a class="btn btn-sm btn-outline-primary ws-meilisearch-rag-fallback__link" href="' + href + '"'
                    + (a.newWindow ? ' target="_blank" rel="noopener"' : '') + '>' + label + '</a></li>';
            }
            return '<li>' + (label ? '<strong>' + label + ':</strong> ' : '')
                + '<a class="ws-meilisearch-rag-fallback__' + escapeAttr(type) + '" href="' + href + '">'
                + escapeText((a.value || '').toString()) + '</a></li>';
        });
        const person = card.person && card.person.name ? card.person : null;
        const personHtml = person
            ? '<div class="ws-meilisearch-rag-fallback__person d-flex align-items-center gap-3 mb-2">'
                + (person.image ? '<img src="' + escapeAttr(person.image.toString()) + '" alt="' + escapeAttr(person.name.toString()) + '" width="64" height="64" loading="lazy" class="ws-meilisearch-rag-fallback__photo rounded-circle" style="object-fit: cover;">' : '')
                + '<div><strong class="d-block">' + escapeText(person.name.toString()) + '</strong>'
                + (person.role ? '<span class="small text-muted">' + escapeText(person.role.toString()) + '</span>' : '')
                + '</div></div>'
            : '';
        turn.fallbackEl.innerHTML =
            '<aside class="ws-meilisearch-rag-fallback alert alert-light border mt-3" role="complementary">'
            + (card.heading ? '<h3 class="h6 mb-2">' + escapeText(card.heading.toString()) + '</h3>' : '')
            + (card.text ? '<p class="small text-muted mb-2">' + escapeText(card.text.toString()) + '</p>' : '')
            + personHtml
            + '<ul class="list-unstyled mb-0 d-flex flex-wrap gap-3">' + items.join('') + '</ul>'
            + '</aside>';
    }

    const THUMB_UP = '<path d="M7 10v11H3V10zM7 10l4-8a3 3 0 0 1 3 3v4h6a2 2 0 0 1 2 2.3l-1.4 8A2 2 0 0 1 18.6 21H7"/>';
    const THUMB_DOWN = '<path d="M17 14V3h4v11zM17 14l-4 8a3 3 0 0 1-3-3v-4H4a2 2 0 0 1-2-2.3l1.4-8A2 2 0 0 1 5.4 3H17"/>';

    function parseReasons(json) {
        try {
            const list = JSON.parse(json || '[]');
            return Array.isArray(list) ? list.filter(function (r) { return r && r.key && r.label; }) : [];
        } catch (e) {
            return [];
        }
    }

    // "Contact support" as a card after "not helpful", so the visitor gets on.
    // While the support card stands below, the same link in the thumbs row
    // would be offered twice.
    function showRowSupport(row, show) {
        const link = row.querySelector('.ws-meilisearch-rag-feedback__support');
        if (link) link.hidden = !show;
    }

    function supportCard(href, text, linkLabel) {
        if (!href) return '';
        return '<div class="card ws-meilisearch-rag-feedback-card"><div class="card-body py-2">'
            + '<p class="small mb-2">' + escapeText(text) + '</p>'
            + '<a class="btn btn-sm btn-primary" href="' + escapeAttr(href) + '">' + escapeText(linkLabel) + '</a>'
            + '</div></div>';
    }

    function feedbackButton(rating, label) {
        return '<button type="button" class="ws-meilisearch-rag-feedback__btn" data-rag-rating="' + rating + '"'
            + ' aria-pressed="false" aria-label="' + escapeAttr(label) + '" title="' + escapeAttr(label) + '">'
            + '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"'
            + ' stroke-linejoin="round" aria-hidden="true" focusable="false">' + (rating > 0 ? THUMB_UP : THUMB_DOWN) + '</svg>'
            + '</button>';
    }

    function renderSuggestions(container, items, heading) {
        if (!container) return;
        if (!items.length) { container.innerHTML = ''; return; }
        const buttons = items.map(function (s) {
            const label = escapeText((s.label || '').toString());
            const value = (s.value || '').toString();
            const type = (s.type || 'followup').toString();
            if (type === 'recommend') {
                return '<a class="ws-meilisearch-rag-suggestion ws-meilisearch-rag-suggestion--recommend btn btn-sm btn-outline-secondary"'
                    + ' href="' + escapeAttr(value) + '" target="_blank" rel="noopener">' + label + '</a>';
            }
            return '<button type="button"'
                + ' class="ws-meilisearch-rag-suggestion ws-meilisearch-rag-suggestion--' + escapeAttr(type) + ' btn btn-sm btn-outline-primary"'
                + ' data-suggestion-value="' + escapeAttr(value) + '">' + label + '</button>';
        }).join('');
        container.innerHTML =
            (heading ? '<small class="text-muted d-block mb-2">' + escapeText(heading) + '</small>' : '')
            + '<div class="d-flex flex-wrap gap-2">' + buttons + '</div>';
    }

    function escapeText(s) {
        return String(s).replace(/[&<>]/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;' }[c];
        });
    }

    // Index the sources of a turn by their document id.
    function sourcesById(sources) {
        const byId = Object.create(null);
        (sources || []).forEach(function (src) {
            const id = (src && src.id ? src.id : '').toString();
            if (id !== '') { byId[id] = src; }
        });
        return byId;
    }

    // Walk the citation blocks the model emits and hand each one to `render`.
    // Two formats occur in practice: the "[id=pages-7]" the prompt asks for
    // and the bare "[pages-7, pages-9]" the model falls back to, so tokens are
    // matched against the actual source ids rather than against a fixed shape.
    // A block whose tokens are all unknown is prose ("[NOTE]") and stays as it
    // is; a block of purely knowledge_resource hits is dropped, because that
    // corpus is internal grounding and must not surface as a link or a raw id.
    function rewriteCitations(text, sources, render) {
        const byId = sourcesById(sources);
        return String(text).replace(/(\s*)\[([^\[\]]+)\]/g, function (whole, leadingWs, inner) {
            const tokens = inner.match(/[A-Za-z0-9_:.-]+/g);
            if (!tokens) { return whole; }
            const matched = [];
            const seen = Object.create(null);
            let knowledgeResourceMatches = 0;
            tokens.forEach(function (token) {
                const src = byId[token];
                if (!src || seen[token]) { return; }
                if ((src.type || '').toString() === 'knowledge_resource') {
                    knowledgeResourceMatches++;
                    return;
                }
                seen[token] = true;
                matched.push({ id: token, src: src });
            });
            if (matched.length === 0) {
                return knowledgeResourceMatches > 0 ? '' : whole;
            }
            // The whole block goes to the renderer, not one token at a time,
            // so it can group documents that share a citation label.
            return leadingWs + render(matched);
        });
    }

    // Plain-text pass used while tokens are still arriving: drop the markers
    // rather than link them, so they don't flicker into place mid-stream. The
    // second replace hides a citation the model has only half-written yet.
    function stripCitations(text, sources) {
        return rewriteCitations(text, sources, function () { return ''; })
            .replace(/\s*\[[^\[\]]*$/, '');
    }

    // Final render: citation markers become numbered references and the
    // numbers are explained in a legend after the text. Mirrors
    // RagAnswer::getAnswerHtml() so the streamed answer and the
    // server-rendered one look the same.
    function renderAnswerHtml(text, sources) {
        const refs = Object.create(null);
        const order = [];
        // Media sources are numbered on their own (mirrors CitationRenderer).
        const counters = { doc: 0, media: 0 };
        const linked = rewriteCitations(escapeText(text), sources, function (matched) {
            // Numbers are handed out in order of first appearance and reused,
            // so a document cited five times stays reference 1. Sources that
            // would read identically — the same topic per discipline, say —
            // collapse onto one number: two references a reader cannot tell
            // apart are noise wherever they are shown.
            const numbers = [];
            matched.forEach(function (hit) {
                const text = citationText(hit.src, hit.id);
                if (!refs[text]) {
                    const media = citationMedia(hit.src);
                    const kind = media ? 'media' : 'doc';
                    counters[kind]++;
                    refs[text] = {
                        number: counters[kind],
                        text: text,
                        uri: media && media.url ? media.url : (hit.src.uri || hit.src.publicUrl || '').toString(),
                        note: (hit.src.citationNote || '').toString().trim(),
                        media: media
                    };
                    order.push(refs[text]);
                }
                if (numbers.indexOf(refs[text]) === -1) { numbers.push(refs[text]); }
            });
            numbers.sort(function (a, b) {
                return (a.media ? 1 : 0) - (b.media ? 1 : 0) || a.number - b.number;
            });
            return numbers.map(function (ref) {
                return ref.media ? mediaAnchor(ref) : BRACKET_OPEN + citationAnchor(ref, String(ref.number)) + BRACKET_CLOSE;
            }).join('');
        });
        // Markdown last, exactly as the server does: escaping left the
        // markers alone and the citation texts must not be re-scanned.
        const bold = formatText(linked);

        return bold
            + mediaBlock(order.filter(function (ref) { return ref.media; }))
            + citationLegend(order.filter(function (ref) { return !ref.media; }));
    }

    const MAX_MEDIA_CARDS = 3;

    // The media payload a RagCitationLabelsEvent listener attached, or null
    // for an ordinary document (mirrors CitationRenderer::media()).
    function citationMedia(src) {
        const media = src && src.citationMedia;
        if (!media || typeof media !== 'object' || !(media.title || '').toString().trim()) { return null; }
        const out = {};
        Object.keys(media).forEach(function (key) { out[key] = (media[key] || '').toString().trim(); });
        return out;
    }

    // Inline reference to a media source, with a play mark.
    function mediaAnchor(ref) {
        const label = '<span class="ws-meilisearch-rag-citation__play" aria-hidden="true"></span>' + ref.number;
        if (ref.uri === '') {
            return '<abbr class="ws-meilisearch-rag-citation ws-meilisearch-rag-citation--media" title="' + escapeAttr(ref.text) + '">' + label + '</abbr>';
        }
        return '<a href="' + escapeAttr(ref.uri) + '" title="' + escapeAttr(ref.text)
            + '" target="_blank" rel="noopener" class="ws-meilisearch-rag-citation ws-meilisearch-rag-citation--media">' + label + '</a>';
    }

    // The media cards between the answer and the source list, first-cited
    // first (mirrors
    // CitationRenderer::mediaBlock(); no whitespace between tags, the answer
    // sits in a white-space: pre-wrap element).
    function mediaBlock(refs) {
        if (!refs.length) { return ''; }
        // A clip that plays in the card comes first (mirrors CitationRenderer).
        refs = refs.slice().sort(function (a, b) {
            const va = a.media && a.media.video ? 0 : 1;
            const vb = b.media && b.media.video ? 0 : 1;
            return va !== vb ? va - vb : a.number - b.number;
        }).slice(0, MAX_MEDIA_CARDS);
        const first = refs[0].media || {};
        let html = '<div class="ws-meilisearch-rag-media">';
        if (first.heading) { html += '<p class="ws-meilisearch-rag-media__heading">' + escapeText(first.heading) + '</p>'; }
        if (first.intro) { html += '<p class="ws-meilisearch-rag-media__intro">' + escapeText(first.intro) + '</p>'; }
        refs.forEach(function (ref, index) {
            if (index === 1 && first.more) { html += '<p class="ws-meilisearch-rag-media__more">' + escapeText(first.more) + '</p>'; }
            if (index === 1) { html += '<div class="ws-meilisearch-rag-media__list">'; }
            html += mediaCard(ref, index === 0);
        });
        if (refs.length > 1) { html += '</div>'; }
        refs.map(function (ref) { return ref.note || ''; })
            .filter(function (note, i, all) { return note !== '' && all.indexOf(note) === i; })
            .forEach(function (note) { html += '<p class="ws-meilisearch-rag-media__note">' + escapeText(note) + '</p>'; });

        return html + '</div>';
    }

    // A card that plays its clip itself (media.video): no link around it, the
    // title and the call to action link to the page (mirrors
    // CitationRenderer::videoCard()).
    function videoCard(ref, primary, cls) {
        const m = ref.media || {};
        const link = function (html) {
            return ref.uri === '' ? html : '<a href="' + escapeAttr(ref.uri) + '" target="_blank" rel="noopener">' + html + '</a>';
        };
        return '<div class="' + cls + ' ws-meilisearch-rag-media__card--video">'
            + '<video class="ws-meilisearch-rag-media__video" controls preload="metadata" playsinline src="' + escapeAttr(m.video) + '"></video>'
            + '<span class="ws-meilisearch-rag-media__body">'
            + '<span class="ws-meilisearch-rag-media__title"><span class="ws-meilisearch-rag-media__number">' + ref.number + '</span>' + link(escapeText(m.title || '')) + '</span>'
            + (m.context ? '<span class="ws-meilisearch-rag-media__context">' + escapeText(m.context) + '</span>' : '')
            + (primary && m.cta && ref.uri !== ''
                ? '<span class="ws-meilisearch-rag-media__foot"><a class="ws-meilisearch-rag-media__cta" href="' + escapeAttr(ref.uri) + '" target="_blank" rel="noopener">' + escapeText(m.cta) + '</a></span>'
                : '')
            + '</span></div>';
    }

    function mediaCard(ref, primary) {
        const m = ref.media || {};
        const cls = 'ws-meilisearch-rag-media__card' + (primary ? ' ws-meilisearch-rag-media__card--primary' : '');
        if (m.video) { return videoCard(ref, primary, cls); }
        const inner = '<span class="ws-meilisearch-rag-media__thumb" aria-hidden="true">'
            + (m.image ? '<img class="ws-meilisearch-rag-media__image" src="' + escapeAttr(m.image) + '" alt="" loading="lazy">' : '')
            + '<span class="ws-meilisearch-rag-media__play"></span>'
            + (m.start ? '<span class="ws-meilisearch-rag-media__start">' + escapeText(m.start) + '</span>' : '')
            + '</span>'
            + '<span class="ws-meilisearch-rag-media__body">'
            + '<span class="ws-meilisearch-rag-media__title"><span class="ws-meilisearch-rag-media__number">' + ref.number + '</span>' + escapeText(m.title || '') + '</span>'
            + (m.context ? '<span class="ws-meilisearch-rag-media__context">' + escapeText(m.context) + '</span>' : '')
            + (primary && m.meta ? '<span class="ws-meilisearch-rag-media__meta">' + escapeText(m.meta) + '</span>' : '')
            + (primary ? mediaFoot(m) : mediaAccess(m))
            + '</span>';
        if (ref.uri === '') { return '<div class="' + cls + '">' + inner + '</div>'; }
        return '<a class="' + cls + '" href="' + escapeAttr(ref.uri) + '" target="_blank" rel="noopener">' + inner + '</a>';
    }

    // What a citation is called: the label a RagCitationLabelsEvent listener
    // set plus its qualifier, falling back to the title and then the id.
    function citationText(src, id) {
        const label = (src.citationLabel || src.title || '').toString().trim() || id;
        const qualifier = (src.citationQualifier || '').toString().trim();

        return qualifier === '' ? label : label + ' (' + qualifier + ')';
    }

    // One inline reference: the number, linking to the document, with the full
    // citation text as its tooltip. Documents without a uri become an <abbr>,
    // which still carries the tooltip.
    function citationAnchor(ref, label) {
        if (ref.uri === '') {
            return '<abbr title="' + escapeAttr(ref.text) + '">' + escapeText(label) + '</abbr>';
        }
        return '<a href="' + escapeAttr(ref.uri) + '" title="' + escapeAttr(ref.text)
            + '" rel="noopener" class="ws-meilisearch-rag-citation">' + escapeText(label) + '</a>';
    }

    // Explains the numbers, listing only what the answer actually cited. An
    // <ol> so the browser numbers the rows — references were handed out in
    // appearance order, so the two line up. Notes follow, each distinct note
    // once (mirrors CitationRenderer::legend()).
    function citationLegend(order) {
        if (order.length === 0) { return ''; }
        const rows = order.map(function (ref) {
            const text = escapeText(ref.text);
            return ref.uri === ''
                ? '<li>' + text + '</li>'
                : '<li><a href="' + escapeAttr(ref.uri) + '" rel="noopener">' + text + '</a></li>';
        }).join('');
        const notes = order.map(function (ref) { return ref.note || ''; })
            .filter(function (note, i, all) { return note !== '' && all.indexOf(note) === i; })
            .map(function (note) { return '<p class="ws-meilisearch-rag-citation-note">' + escapeText(note) + '</p>'; })
            .join('');

        return '<ol class="ws-meilisearch-rag-citations">' + rows + '</ol>' + notes;
    }

    // Fixed notes a RagAnswerNotesEvent listener attached to the answer,
    // below the source list (mirrors CitationRenderer::notes()).
    function renderNotes(notes) {
        return notes
            .map(function (note) { return (note || '').toString().trim(); })
            .filter(function (note) { return note !== ''; })
            .map(function (note) { return '<p class="ws-meilisearch-rag-answer-note">' + escapeText(note) + '</p>'; })
            .join('');
    }

    function renderMarkdownLight(text) {
        return formatText(escapeText(text));
    }

    // The brackets around a document reference are their own elements, so a
    // chat layout that draws the number as a box can hide them (mirrors
    // CitationRenderer::BRACKET_*).
    const BRACKET_OPEN = '<span class="ws-meilisearch-rag-citation__bracket">[</span>';
    const BRACKET_CLOSE = '<span class="ws-meilisearch-rag-citation__bracket">]</span>';
    // Mirrors CitationRenderer::CALLOUT.
    const CALLOUT = /^(?:<strong>|<em>)?\s*(?:Wichtig|Hinweis|Achtung|Tipp|Beachten Sie|Important|Note|Warning|Tip|Attention|Remarque|Belangrijk|Let op|Importante|Nota|Önemli|Uwaga|Ważne|Важно|Внимание|Примечание)(?![\p{L}\p{N}_])/iu;
    const LOCK_ICON = '<svg class="ws-meilisearch-rag-media__lock" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="5" y="11" width="14" height="10"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>';

    function formatText(html) {
        return blocks(markdownLight(html));
    }

    // Block structure on top of markdown-light: paragraphs, numbered and
    // bulleted lists (a bullet indented under a numbered step nests into it)
    // and callouts — a paragraph opening with "Wichtig", "Note" … together
    // with a list right after it. Mirrors CitationRenderer::blocks().
    function blocks(html) {
        const out = [];
        let paragraph = [];
        let list = null;
        function flushParagraph() {
            if (paragraph.length) { out.push({ type: 'p', content: paragraph.join('<br>') }); paragraph = []; }
        }
        function flushList() {
            if (list) { out.push({ type: 'list', content: list }); list = null; }
        }
        String(html).split(/\r\n|\r|\n/).forEach(function (line) {
            if (line.trim() === '') { flushParagraph(); flushList(); return; }
            const o = line.match(/^[ \t]{0,3}(\d{1,3})[.)][ \t]+(.*)$/);
            const b = line.match(/^([ \t]*)[-*•][ \t]+(.*)$/);
            if (b && list && list.tag === 'ol' && b[1].length >= 2) {
                list.items[list.items.length - 1].sub.push(b[2]);
                return;
            }
            if (o || b) {
                const tag = o ? 'ol' : 'ul';
                flushParagraph();
                if (list && list.tag !== tag) { flushList(); }
                if (!list) { list = { tag: tag, start: o ? parseInt(o[1], 10) : 1, items: [] }; }
                list.items.push({ text: o ? o[2] : b[2], sub: [] });
                return;
            }
            if (list && /^[ \t]{2,}\S/.test(line)) {
                list.items[list.items.length - 1].text += '<br>' + line.trim();
                return;
            }
            flushList();
            paragraph.push(line.trim());
        });
        flushParagraph();
        flushList();

        let html2 = '';
        for (let i = 0; i < out.length; i++) {
            const block = out[i];
            if (block.type === 'p' && CALLOUT.test(block.content)) {
                let inner = '<p>' + block.content + '</p>';
                if (out[i + 1] && out[i + 1].type === 'list') { inner += listHtml(out[++i].content); }
                html2 += '<div class="ws-meilisearch-rag-callout">' + inner + '</div>';
                continue;
            }
            html2 += block.type === 'p' ? '<p>' + block.content + '</p>' : listHtml(block.content);
        }
        return html2;
    }

    function listHtml(list) {
        let html = '<' + list.tag + (list.tag === 'ol' && list.start > 1 ? ' start="' + list.start + '"' : '') + '>';
        list.items.forEach(function (item) {
            html += '<li>' + item.text;
            if (item.sub.length) { html += '<ul><li>' + item.sub.join('</li><li>') + '</li></ul>'; }
            html += '</li>';
        });
        return html + '</' + list.tag + '>';
    }

    // Bottom line of the large media card: call to action and, for content
    // behind a login, the access hint with a lock (mirrors mediaFoot()).
    function mediaFoot(m) {
        const cta = m.cta ? '<span class="ws-meilisearch-rag-media__cta">' + escapeText(m.cta) + '</span>' : '';
        const access = mediaAccess(m);
        return (cta + access) === '' ? '' : '<span class="ws-meilisearch-rag-media__foot">' + cta + access + '</span>';
    }

    function mediaAccess(m) {
        return m.access ? '<span class="ws-meilisearch-rag-media__access">' + LOCK_ICON + escapeText(m.access) + '</span>' : '';
    }

    // Markdown-light on already-escaped text. The model writes markdown
    // whether asked to or not, and anything not translated here reaches the
    // reader as literal syntax — "### Voraussetzungen" with the hashes,
    // "*Hinweis:*" with the asterisks, a row of dashes where a rule was meant.
    // Mirrors CitationRenderer::markdownLight().
    //
    // Inline-only on purpose: the answer sits in a <p> with white-space:
    // pre-wrap, so a heading becomes bold rather than an <h3> and the line
    // structure the model produced survives.
    function markdownLight(html) {
        return html
            // "### Heading" and its trailing hashes, at the start of a line.
            .replace(/^[ \t]{0,3}#{1,6}[ \t]+(.+?)[ \t]*#*[ \t]*$/gm, '<strong>$1</strong>')
            // A horizontal rule has no place inside a paragraph; drop the line.
            .replace(/^[ \t]{0,3}(?:-{3,}|\*{3,}|_{3,})[ \t]*\n?/gm, '')
            // **bold** before *italic*, so the double asterisks are consumed
            // first and leave no stray <em> behind.
            .replace(/\*\*([^*\n]+?)\*\*/g, '<strong>$1</strong>')
            // *italic* — one asterisk pair on a line. A bullet ("* item") has
            // no closing partner and stays as it is.
            .replace(/(^|[^*])\*([^*\n]+?)\*(?!\*)/g, '$1<em>$2</em>')
            .replace(/`([^`\n]+?)`/g, '<code>$1</code>')
            // [text](https://…) — a markdown link the model copied from a
            // source; without this the reader saw "[url](url)" (LINEAR 18.11.2026).
            .replace(/\[([^\]\n]+)\]\((https:\/\/[^\s<>"()]+)\)/g, '<a href="$2" target="_blank" rel="noopener">$1</a>')
            // A bare https URL becomes a link (fixed replies carry them, e.g.
            // a manufacturer's help). Trailing punctuation stays outside.
            .replace(/(^|[\s(])(https:\/\/[^\s<>"]+?)(?=[.,;:!?)]*(?:\s|$))/g, '$1<a href="$2" target="_blank" rel="noopener">$2</a>');
    }

    function escapeAttr(s) {
        return escapeText(s).replace(/"/g, '&quot;');
    }

    function newTurnKey() {
        const bytes = new Uint8Array(16);
        (window.crypto || window.msCrypto).getRandomValues(bytes);
        return Array.prototype.map.call(bytes, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    }

    const STOP_ICON = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><rect x="6" y="6" width="12" height="12" rx="2"/></svg>';

    function boot(scope) {
        (scope || document).querySelectorAll('[data-ws-meilisearch-rag-stream]').forEach(init);
    }
    // Exported so the chat widget can wire markup it injects after page load.
    window.wsMeilisearchRagStreamInit = boot;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { boot(); });
    } else {
        boot();
    }
})();
