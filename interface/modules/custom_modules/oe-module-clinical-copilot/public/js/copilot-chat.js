(function () {
    'use strict';

    var suggestedPrompts = [
        { label: 'Brief me on this patient', category: 'pre-visit-briefing', autoSubmit: true },
        { label: 'What medications is this patient on?', category: 'medications', autoSubmit: true },
        { label: 'Are there any interactions with [drug]?', category: 'medications', autoSubmit: false },
        { label: 'What are the latest labs?', category: 'labs', autoSubmit: true },
        { label: 'Any abnormal results?', category: 'labs', autoSubmit: true },
        { label: 'Show me the A1c trend', category: 'labs', autoSubmit: true },
        { label: 'When was the last visit?', category: 'visit-history', autoSubmit: true },
        { label: 'What did we discuss last time?', category: 'visit-history', autoSubmit: true },
        { label: 'Has this patient been seen in the ER?', category: 'visit-history', autoSubmit: true },
        { label: "What's due for this patient?", category: 'preventive-care', autoSubmit: true }
    ];
    var categoryLabels = {
        'pre-visit-briefing': 'Pre-Visit',
        medications: 'Medications',
        labs: 'Labs',
        'visit-history': 'Visit History',
        'preventive-care': 'Preventive Care'
    };

    var root = document.getElementById('clinical-copilot-root');
    if (!root) {
        return;
    }

    var pid = String(root.dataset.pid || '0');
    var state = {
        conversationId: '',
        pid: pid,
        isLoading: false,
        lastUserMessage: '',
        hadHistoryFromServer: false,
        loadingNode: null
    };
    var conversationStorageKey = 'clinicalCopilotConversation:' + state.pid;

    renderShell();

    var historyEl = document.getElementById('copilot-history');
    var messageInput = document.getElementById('copilot-message');
    var sendButton = document.getElementById('copilot-send');
    var newButton = document.getElementById('copilot-new');
    var clearButton = document.getElementById('copilot-clear');
    var retryButton = document.getElementById('copilot-retry');
    var suggestionsEl = document.getElementById('copilot-suggestions');

    function renderShell() {
        root.innerHTML = [
            '<div class="copilot-resize-handle" id="copilot-resize-handle"></div>',
            '<div class="copilot-header">',
            '<div class="copilot-title">Clinical Co-Pilot</div>',
            '<div class="copilot-controls">',
            '<button id="copilot-new" type="button" class="copilot-control-btn">New conversation</button>',
            '<button id="copilot-clear" type="button" class="copilot-control-btn">Clear view</button>',
            '<button id="copilot-retry" type="button" class="copilot-control-btn" disabled>Retry</button>',
            '</div>',
            '</div>',
            '<div class="copilot-history" id="copilot-history"></div>',
            '<div class="copilot-composer">',
            '<textarea id="copilot-message" placeholder="Ask about this patient..."></textarea>',
            '<button id="copilot-send" type="button">Send</button>',
            '</div>',
            '<div class="copilot-suggestions" id="copilot-suggestions"></div>'
        ].join('');
    }

    function getApiCsrfToken() {
        var fromRoot = root.dataset.apiCsrf || '';
        if (fromRoot !== '') {
            return fromRoot;
        }
        if (typeof top !== 'undefined' && top.api_csrf_token_js) {
            return String(top.api_csrf_token_js);
        }
        return '';
    }

    function restoreConversationId() {
        try {
            var s = sessionStorage.getItem(conversationStorageKey);
            if (s && typeof s === 'string' && s.length >= 16) {
                state.conversationId = s;
            }
        } catch (ignore) {
        }
    }

    function persistConversationId() {
        if (!state.conversationId) {
            return;
        }
        try {
            sessionStorage.setItem(conversationStorageKey, state.conversationId);
        } catch (ignore) {
        }
    }

    function clearTranscriptView() {
        if (!historyEl) {
            return;
        }
        historyEl.innerHTML = '';
    }

    var sectionLabelPattern = /^(Patient:|Active Medications:|Problem List:|Allergies:|Recent Labs:|Vital Signs(?: \([^)]*\))?:|Recent Encounters:|Immunizations:|Preventive Care(?:\s+Gaps)?:|Drug Interaction Check:|WARNING:)/;
    var patientLinePattern = /^Patient:\s/;
    var noneOnFilePattern = /None on file\.|No gaps identified\.|Rules not yet configured\./;

    function formatAssistantContent(text) {
        var frag = document.createDocumentFragment();
        var sections = text.split(/\n\n+/);
        for (var s = 0; s < sections.length; s++) {
            var section = sections[s].trim();
            if (section === '') {
                continue;
            }
            var div = document.createElement('div');
            if (patientLinePattern.test(section)) {
                div.className = 'copilot-content-patient';
                div.textContent = section;
            } else if (sectionLabelPattern.test(section)) {
                div.className = 'copilot-content-section';
                var lines = section.split('\n');
                var headerLine = lines[0];
                var labelMatch = headerLine.match(sectionLabelPattern);
                var labelText = labelMatch ? labelMatch[0] : headerLine;
                var headerRemainder = labelMatch ? headerLine.slice(labelText.length).trim() : '';
                var label = document.createElement('div');
                label.className = 'copilot-content-label';
                label.textContent = labelText;
                div.appendChild(label);
                if (headerRemainder !== '') {
                    var hval = document.createElement('div');
                    hval.className = 'copilot-content-value';
                    if (noneOnFilePattern.test(headerRemainder)) {
                        hval.classList.add('copilot-content-empty');
                    }
                    hval.textContent = headerRemainder;
                    div.appendChild(hval);
                }
                for (var l = 1; l < lines.length; l++) {
                    var line = lines[l];
                    var val = document.createElement('div');
                    val.className = 'copilot-content-value';
                    if (noneOnFilePattern.test(line)) {
                        val.classList.add('copilot-content-empty');
                    }
                    val.textContent = line;
                    div.appendChild(val);
                }
            } else {
                div.className = 'copilot-content-section';
                div.textContent = section;
            }
            frag.appendChild(div);
        }
        return frag;
    }

    function renderMessageCard(message) {
        if (!historyEl) {
            return;
        }
        var card = document.createElement('div');
        card.className = 'copilot-message copilot-message-' + (message.role === 'You' ? 'user' : 'assistant');
        var top = document.createElement('div');
        top.className = 'copilot-message-top';
        var isAssistant = message.role !== 'You';
        var badge = document.createElement('span');
        badge.className = 'copilot-role-badge' + (isAssistant ? ' copilot-role-badge-assistant' : '');
        badge.textContent = message.role;
        top.appendChild(badge);
        if (message.meta) {
            var meta = document.createElement('span');
            meta.className = 'copilot-message-meta';
            meta.textContent = message.meta;
            top.appendChild(meta);
        }
        var body = document.createElement('div');
        body.className = 'copilot-message-body';
        if (isAssistant) {
            body.appendChild(formatAssistantContent(message.content || ''));
        } else {
            body.textContent = message.content || '';
        }
        card.appendChild(top);
        card.appendChild(body);
        if (message.footer) {
            var footer = document.createElement('div');
            footer.className = 'copilot-message-footer';
            footer.textContent = message.footer;
            card.appendChild(footer);
        }
        historyEl.appendChild(card);
        historyEl.scrollTop = historyEl.scrollHeight;
    }

    function resolveApiBaseUrl() {
        if (typeof window.webroot_url === 'string') {
            const value = window.webroot_url.trim();
            if (value !== '' && value !== 'undefined' && value !== 'null') {
                return value;
            }
        }
        return window.location.origin;
    }

    /**
     * OpenEMR JsonResponse often wraps payload in { data: ... }.
     * @param {object} payload
     * @returns {object}
     */
    function unwrapApiPayload(payload) {
        if (payload && typeof payload === 'object' && Object.prototype.hasOwnProperty.call(payload, 'data')) {
            return payload.data;
        }
        return payload;
    }

    function formatHistoryMessage(msg) {
        var role = msg.role === 'user' ? 'You' : 'Copilot';
        var footer = '';
        if (msg.role === 'assistant' && msg.verification_status) {
            footer += 'Verification: ' + String(msg.verification_status);
        }
        if (Array.isArray(msg.citations) && msg.citations.length > 0) {
            footer += (footer ? ' | ' : '') + 'Citations: ' + String(msg.citations.length);
        }
        var meta = msg.created_at ? String(msg.created_at) : '';
        return { role: role, content: msg.content != null ? String(msg.content) : '', footer: footer, meta: meta };
    }

    function setLoadingState(isLoading) {
        state.isLoading = isLoading;
        if (messageInput) {
            messageInput.disabled = isLoading;
        }
        if (sendButton) {
            sendButton.disabled = isLoading;
        }
        if (newButton) {
            newButton.disabled = isLoading;
        }
        if (clearButton) {
            clearButton.disabled = isLoading;
        }
        if (retryButton) {
            retryButton.disabled = isLoading || !state.lastUserMessage;
        }
        if (isLoading) {
            state.loadingNode = {
                role: 'Copilot',
                content: 'Preparing a response...',
                footer: 'Working',
                meta: ''
            };
            renderMessageCard(state.loadingNode);
        } else if (historyEl && state.loadingNode) {
            var loadingCards = historyEl.querySelectorAll('.copilot-message .copilot-message-body');
            for (var i = loadingCards.length - 1; i >= 0; i--) {
                if (loadingCards[i].textContent === 'Preparing a response...') {
                    var parent = loadingCards[i].closest('.copilot-message');
                    if (parent) {
                        parent.remove();
                        break;
                    }
                }
            }
            state.loadingNode = null;
        }
    }

    function mapErrorMessage(status, raw, payload) {
        if (status === 400) {
            return 'No active patient in session. Open a patient chart first.';
        }
        if (status === 403) {
            return 'You are not authorized to access this patient context.';
        }
        if (status === 503) {
            return 'Clinical Co-Pilot is currently unavailable. Check module settings.';
        }
        if (raw && raw.error) {
            return String(raw.error);
        }
        return payload.message || payload.error || 'Request failed (' + status + ')';
    }

    function renderError(status, raw, payload, recoverable) {
        renderMessageCard({
            role: 'Copilot',
            content: mapErrorMessage(status, raw, payload),
            footer: recoverable ? 'You can retry the last request.' : ''
        });
        if (retryButton) {
            retryButton.disabled = !recoverable || !state.lastUserMessage;
        }
    }

    async function loadHistoryIfAny() {
        if (!state.conversationId) {
            return;
        }
        var apiCsrf = getApiCsrfToken();
        if (!apiCsrf) {
            return;
        }
        try {
            if (typeof top !== 'undefined' && typeof top.restoreSession === 'function') {
                top.restoreSession();
            }
            var url = resolveApiBaseUrl() + '/apis/default/api/copilot/history/' + encodeURIComponent(state.conversationId);
            var response = await fetch(url, {
                method: 'GET',
                credentials: 'same-origin',
                headers: { APICSRFTOKEN: apiCsrf }
            });
            var payload = await response.json().catch(function () { return {}; });
            var raw = unwrapApiPayload(payload);
            if (!response.ok) {
                return;
            }
            var messages = raw && raw.messages;
            if (!Array.isArray(messages) || messages.length === 0) {
                return;
            }
            state.hadHistoryFromServer = true;
            clearTranscriptView();
            messages.forEach(function (msg) {
                if (!msg || typeof msg !== 'object') {
                    return;
                }
                renderMessageCard(formatHistoryMessage(msg));
            });
        } catch (ignore) {
        }
    }

    var categoryOrder = ['pre-visit-briefing', 'medications', 'labs', 'visit-history', 'preventive-care'];
    var activeTab = categoryOrder[0];

    function renderSuggestions() {
        if (!suggestionsEl) {
            return;
        }
        suggestionsEl.innerHTML = '';

        // Tab row
        var tabRow = document.createElement('div');
        tabRow.className = 'copilot-tab-row';
        categoryOrder.forEach(function (cat) {
            var tab = document.createElement('button');
            tab.type = 'button';
            tab.className = 'copilot-tab' + (cat === activeTab ? ' copilot-tab-active' : '');
            tab.textContent = categoryLabels[cat] || cat;
            tab.addEventListener('click', function () {
                activeTab = cat;
                renderSuggestions();
            });
            tabRow.appendChild(tab);
        });
        suggestionsEl.appendChild(tabRow);

        // Chips for active tab
        var chips = document.createElement('div');
        chips.className = 'copilot-suggestion-chips';
        suggestedPrompts.forEach(function (prompt) {
            if (prompt.category !== activeTab) {
                return;
            }
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'copilot-chip';
            btn.textContent = prompt.label;
            btn.setAttribute('data-prompt-category', prompt.category);
            btn.addEventListener('click', function () {
                hideSuggestions();
                if (prompt.autoSubmit) {
                    sendMessage(prompt.label);
                } else if (messageInput) {
                    messageInput.value = prompt.label;
                    messageInput.focus();
                    var bracketOpen = prompt.label.indexOf('[');
                    var bracketClose = prompt.label.indexOf(']');
                    if (bracketOpen !== -1 && bracketClose !== -1) {
                        messageInput.setSelectionRange(bracketOpen + 1, bracketClose);
                    }
                }
            });
            chips.appendChild(btn);
        });
        suggestionsEl.appendChild(chips);
        suggestionsEl.style.display = '';
    }

    function hideSuggestions() {
        if (suggestionsEl) {
            suggestionsEl.style.display = 'none';
        }
    }

    function startNewConversation() {
        state.conversationId = '';
        state.hadHistoryFromServer = false;
        state.lastUserMessage = '';
        if (retryButton) {
            retryButton.disabled = true;
        }
        try {
            sessionStorage.removeItem(conversationStorageKey);
        } catch (ignore) {
        }
        clearTranscriptView();
        renderSuggestions();
    }

    function retryLastRequest() {
        if (!state.lastUserMessage || state.isLoading) {
            return;
        }
        sendMessage(state.lastUserMessage, true);
    }

    async function sendMessage(initialMessage, isRetry) {
        const message = initialMessage || (messageInput ? messageInput.value.trim() : '');
        if (!message || state.isLoading) {
            return;
        }
        hideSuggestions();
        if (!isRetry) {
            state.lastUserMessage = message;
        }
        renderMessageCard({ role: 'You', content: message });
        if (messageInput && !initialMessage) {
            messageInput.value = '';
        }
        setLoadingState(true);

        try {
            if (typeof top !== 'undefined' && typeof top.restoreSession === 'function') {
                top.restoreSession();
            }
            var apiCsrf = getApiCsrfToken();
            if (!apiCsrf) {
                setLoadingState(false);
                renderError(0, { error: 'Missing API CSRF token. Reload the patient chart.' }, {}, false);
                return;
            }
            const response = await fetch(resolveApiBaseUrl() + '/apis/default/api/copilot/chat', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'APICSRFTOKEN': apiCsrf
                },
                body: JSON.stringify({
                    message: message,
                    conversationId: state.conversationId
                })
            });
            const payload = await response.json().catch(function () { return {}; });
            const raw = unwrapApiPayload(payload);

            if (!response.ok) {
                setLoadingState(false);
                renderError(response.status, raw || {}, payload || {}, response.status >= 500 || response.status === 0);
                renderSuggestions();
                return;
            }

            const data = raw || {};
            state.conversationId = data.conversationId || state.conversationId;
            persistConversationId();
            var body = data.content || 'No response content returned.';
            var footer = '';
            if (data.verification && data.verification.status) {
                footer = 'Verification: ' + data.verification.status;
            }
            renderMessageCard({ role: 'Copilot', content: body, footer: footer });
            setLoadingState(false);
            renderSuggestions();
        } catch (error) {
            setLoadingState(false);
            renderError(0, { error: 'Unable to process request at this time.' }, {}, true);
            renderSuggestions();
        }
    }

    if (sendButton) {
        sendButton.addEventListener('click', function () {
            hideSuggestions();
            sendMessage();
        });
    }
    if (newButton) {
        newButton.addEventListener('click', function () {
            startNewConversation();
        });
    }
    if (clearButton) {
        clearButton.addEventListener('click', function () {
            clearTranscriptView();
        });
    }
    if (retryButton) {
        retryButton.addEventListener('click', function () {
            retryLastRequest();
        });
    }

    if (messageInput) {
        messageInput.addEventListener('input', function () {
            if (messageInput.value.trim() === '') {
                renderSuggestions();
            } else {
                hideSuggestions();
            }
        });
        messageInput.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' && !event.shiftKey) {
                event.preventDefault();
                hideSuggestions();
                sendMessage();
            }
        });
    }

    (function initResize() {
        var handle = document.getElementById('copilot-resize-handle');
        if (!handle) {
            return;
        }
        var startX, startY, startW, startH;
        handle.addEventListener('mousedown', function (e) {
            e.preventDefault();
            startX = e.clientX;
            startY = e.clientY;
            startW = root.offsetWidth;
            startH = root.offsetHeight;
            document.addEventListener('mousemove', onMove);
            document.addEventListener('mouseup', onUp);
        });
        handle.addEventListener('touchstart', function (e) {
            var t = e.touches[0];
            startX = t.clientX;
            startY = t.clientY;
            startW = root.offsetWidth;
            startH = root.offsetHeight;
            document.addEventListener('touchmove', onTouchMove);
            document.addEventListener('touchend', onTouchEnd);
        });
        function onMove(e) {
            root.style.width = Math.max(300, startW - (e.clientX - startX)) + 'px';
            root.style.height = Math.max(320, startH - (e.clientY - startY)) + 'px';
        }
        function onUp() {
            document.removeEventListener('mousemove', onMove);
            document.removeEventListener('mouseup', onUp);
        }
        function onTouchMove(e) {
            var t = e.touches[0];
            root.style.width = Math.max(300, startW - (t.clientX - startX)) + 'px';
            root.style.height = Math.max(320, startH - (t.clientY - startY)) + 'px';
        }
        function onTouchEnd() {
            document.removeEventListener('touchmove', onTouchMove);
            document.removeEventListener('touchend', onTouchEnd);
        }
    })();

    restoreConversationId();
    renderSuggestions();
    loadHistoryIfAny().then(function () {
        if (!state.hadHistoryFromServer) {
            sendMessage('Prepare a pre-visit briefing.');
        }
    });

    // Expose reinit for patient switches. The demographics iframe calls this
    // via the inline bootstrap script when a new patient is loaded.
    window.ClinicalCopilot = {
        reinit: function (newPid, newCsrf) {
            pid = String(newPid);
            state.pid = pid;
            state.conversationId = '';
            state.hadHistoryFromServer = false;
            state.lastUserMessage = '';
            state.isLoading = false;
            state.loadingNode = null;
            root.dataset.pid = pid;
            root.dataset.apiCsrf = newCsrf;
            conversationStorageKey = 'clinicalCopilotConversation:' + pid;
            activeTab = categoryOrder[0];
            if (retryButton) { retryButton.disabled = true; }
            if (sendButton) { sendButton.disabled = false; }
            if (messageInput) { messageInput.disabled = false; messageInput.value = ''; }
            clearTranscriptView();
            renderSuggestions();
            restoreConversationId();
            loadHistoryIfAny().then(function () {
                if (!state.hadHistoryFromServer) {
                    sendMessage('Prepare a pre-visit briefing.');
                }
            });
        }
    };
})();
