(function () {
    'use strict';

    const root = document.getElementById('clinical-copilot-root');
    if (!root) {
        return;
    }

    root.innerHTML = [
        '<div class="copilot-header">Clinical Co-Pilot</div>',
        '<div class="copilot-history" id="copilot-history"></div>',
        '<div class="copilot-composer">',
        '<textarea id="copilot-message" placeholder="Ask about this patient..."></textarea>',
        '<button id="copilot-send" type="button">Send</button>',
        '</div>'
    ].join('');

    const history = document.getElementById('copilot-history');
    const messageInput = document.getElementById('copilot-message');
    const sendButton = document.getElementById('copilot-send');
    let conversationId = '';

    function appendMessage(role, content) {
        const line = document.createElement('div');
        line.innerHTML = '<strong>' + role + ':</strong> ' + content;
        history.appendChild(line);
        history.scrollTop = history.scrollHeight;
    }

    async function sendMessage(initialMessage) {
        const message = initialMessage || (messageInput ? messageInput.value.trim() : '');
        if (!message) {
            return;
        }
        appendMessage('You', message);
        if (messageInput) {
            messageInput.value = '';
        }

        try {
            const response = await fetch(window.webroot_url + '/apis/default/api/copilot/chat', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify({
                    message: message,
                    conversationId: conversationId
                })
            });
            const payload = await response.json();
            const data = payload.data || payload;
            conversationId = data.conversationId || conversationId;
            appendMessage('Copilot', data.content || 'No response content returned.');
        } catch (error) {
            appendMessage('Copilot', 'Unable to process request at this time.');
        }
    }

    if (sendButton) {
        sendButton.addEventListener('click', function () {
            sendMessage();
        });
    }

    if (messageInput) {
        messageInput.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' && !event.shiftKey) {
                event.preventDefault();
                sendMessage();
            }
        });
    }

    sendMessage('Prepare a pre-visit briefing.');
})();
