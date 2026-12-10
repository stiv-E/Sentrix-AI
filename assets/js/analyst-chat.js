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

    // Voice uses the browser's Web Speech API. The controls stay hidden where it is unsupported.
    const micButton = document.getElementById('analystMicButton');
    const voiceLang = document.getElementById('analystVoiceLang');
    const Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
    let recognition = null;
    let speakNextReply = false;

    function stopSpeaking() {
        if (window.speechSynthesis) window.speechSynthesis.cancel();
    }

    function speak(text) {
        if (!window.speechSynthesis) return;
        stopSpeaking();
        const utterance = new SpeechSynthesisUtterance(text.replace(/[*#`_]/g, ''));
        utterance.lang = voiceLang.value;
        window.speechSynthesis.speak(utterance);
    }

    function setListening(listening) {
        micButton.textContent = listening ? '⏹ Stop' : '🎤 Talk';
        micButton.setAttribute('aria-pressed', String(listening));
    }

    if (Recognition && micButton && voiceLang) {
        micButton.hidden = false;
        voiceLang.hidden = false;
        micButton.addEventListener('click', () => {
            if (recognition) {
                recognition.stop();
                return;
            }
            if (submitButton.disabled) return;
            stopSpeaking();
            let transcript = '';
            let failed = false;
            recognition = new Recognition();
            recognition.lang = voiceLang.value;
            recognition.interimResults = true;
            recognition.onresult = (event) => {
                transcript = Array.from(event.results, (result) => result[0].transcript).join('').trim();
                input.value = transcript.slice(0, 2000);
            };
            recognition.onerror = (event) => {
                failed = true;
                status.textContent = event.error === 'not-allowed'
                    ? 'Microphone access is blocked. Allow it in your browser settings.'
                    : 'Could not hear you (' + event.error + '). Try again or type your question.';
            };
            recognition.onend = () => {
                recognition = null;
                setListening(false);
                if (failed) return;
                if (!transcript) {
                    status.textContent = 'No speech heard. Try again.';
                    return;
                }
                speakNextReply = true;
                form.requestSubmit();
            };
            try {
                recognition.start();
                setListening(true);
                status.textContent = 'Listening…';
            } catch (error) {
                recognition = null;
                status.textContent = 'The microphone could not start. Type your question instead.';
            }
        });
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
        const readAloud = speakNextReply;
        speakNextReply = false;
        stopSpeaking();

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
            if (readAloud) {
                speak(payload.pending_action ? payload.reply + ' Tap Confirm to apply.' : payload.reply);
            }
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
