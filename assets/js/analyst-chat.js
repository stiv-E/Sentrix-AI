(function () {
    const form = document.getElementById('analystChatForm');
    if (!form) return;

    const messages = document.getElementById('analystChatMessages');
    const status = document.getElementById('analystChatStatus');
    const input = document.getElementById('analystChatInput');
    const historyField = form.querySelector('[name="history"]');
    const contextField = form.querySelector('[name="context"]');
    const alertField = form.querySelector('[name="alert_id"]');
    const submitButton = form.querySelector('button[type="submit"]');
    const greeting = messages.firstElementChild.cloneNode(true);
    let history = [];

    function appendMessage(role, text) {
        const message = document.createElement('div');
        message.className = 'analyst-message ' + role;
        message.textContent = text;
        messages.appendChild(message);
        messages.scrollTop = messages.scrollHeight;
        return message;
    }

    function offerAction(action) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'analyst-prompt analyst-confirm';
        button.textContent = 'Confirm: ' + action.label;
        button.addEventListener('click', async () => {
            button.disabled = true;
            const data = new FormData();
            data.set('csrf_token', form.querySelector('[name="csrf_token"]').value);
            data.set('alert_id', action.alert_id);
            data.set('status', action.status);
            try {
                const response = await fetch('api/alert_action.php', { method: 'POST', body: data });
                const payload = await response.json();
                if (!response.ok || !payload.success) {
                    throw new Error(payload.error || 'The alert could not be updated.');
                }
                button.remove();
                appendMessage('assistant', payload.message);
                history = history.concat({ role: 'assistant', content: payload.message }).slice(-10);
                historyField.value = JSON.stringify(history);
            } catch (error) {
                button.disabled = false;
                appendMessage('error', error instanceof Error ? error.message : 'The alert could not be updated.');
            }
        });
        messages.appendChild(button);
        messages.scrollTop = messages.scrollHeight;
    }

    document.addEventListener('sentrix:analyst-context', (event) => {
        contextField.value = event.detail.context;
        alertField.value = '';
        history = [];
        historyField.value = '[]';
        messages.replaceChildren(greeting.cloneNode(true));
        status.textContent = 'Image analysis context updated. Ask a follow-up question.';
    });

    document.querySelectorAll('[data-analyst-alert-id]').forEach((button) => {
        button.addEventListener('click', () => {
            alertField.value = button.dataset.analystAlertId;
            contextField.value = '';
            history = [];
            historyField.value = '[]';
            messages.replaceChildren(greeting.cloneNode(true));
            status.textContent = 'Alert context selected. Ask a follow-up question.';
            form.scrollIntoView({ behavior: 'smooth', block: 'center' });
            input.focus({ preventScroll: true });
        });
    });

    document.querySelectorAll('.analyst-prompt').forEach((button) => {
        button.addEventListener('click', () => {
            input.value = button.textContent.trim();
            input.focus();
        });
    });

    input.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            form.requestSubmit();
        }
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const question = input.value.trim();
        if (!question || submitButton.disabled) return;

        appendMessage('user', question);
        status.textContent = 'Analyst is reviewing the context…';
        submitButton.disabled = true;
        submitButton.classList.add('is-loading');
        submitButton.setAttribute('aria-busy', 'true');

        const formData = new FormData(form);
        formData.set('history', JSON.stringify(history.slice(-10)));
        try {
            const response = await fetch('api/analyst_chat.php', { method: 'POST', body: formData });
            const payload = await response.json();
            if (!response.ok || !payload.success) {
                throw new Error(payload.error || 'The analyst could not complete this request.');
            }

            appendMessage('assistant', payload.reply);
            if (payload.pending_action) offerAction(payload.pending_action);
            history = history.concat(
                { role: 'user', content: question },
                { role: 'assistant', content: payload.reply }
            ).slice(-10);
            historyField.value = JSON.stringify(history);
            input.value = '';
            status.textContent = 'Response ready. Verify recommendations against site procedures.';
        } catch (error) {
            appendMessage('error', error instanceof Error ? error.message : 'Analyst chat is unavailable.');
            status.textContent = 'Message not sent. Review the error and try again.';
        } finally {
            submitButton.disabled = false;
            submitButton.classList.remove('is-loading');
            submitButton.removeAttribute('aria-busy');
        }
    });
})();
