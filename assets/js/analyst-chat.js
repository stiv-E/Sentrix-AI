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
    const readAloud = document.getElementById('analystReadAloud');
    const stopAudio = document.getElementById('analystStopAudio');
    const micStart = document.getElementById('analystMicStart');
    const micStop = document.getElementById('analystMicStop');
    const micStatus = document.getElementById('analystMicStatus');
    const greeting = messages.firstElementChild.cloneNode(true);
    let history = [];
    let recognition = null;
    let micInitialValue = '';
    let micFailed = false;

    readAloud.checked = localStorage.getItem('sentrix-analyst-read-aloud') === 'true';

    function speak(text) {
        if (!('speechSynthesis' in window) || !('SpeechSynthesisUtterance' in window)) {
            status.textContent = 'Audio output is not supported by this browser.';
            return;
        }
        window.speechSynthesis.cancel();
        const utterance = new SpeechSynthesisUtterance(text);
        utterance.onstart = () => { stopAudio.disabled = false; };
        utterance.onend = () => { stopAudio.disabled = true; };
        utterance.onerror = () => { stopAudio.disabled = true; };
        window.speechSynthesis.speak(utterance);
    }

    function appendMessage(role, text) {
        const message = document.createElement('div');
        message.className = 'analyst-message ' + role;
        const content = document.createElement('span');
        content.textContent = text;
        message.appendChild(content);
        if (role === 'assistant' && 'speechSynthesis' in window) {
            const listen = document.createElement('button');
            listen.type = 'button';
            listen.className = 'analyst-speak-button';
            listen.textContent = 'Listen';
            listen.setAttribute('aria-label', 'Read this analyst response aloud');
            listen.addEventListener('click', () => speak(text));
            message.appendChild(listen);
        }
        messages.appendChild(message);
        messages.scrollTop = messages.scrollHeight;
        return message;
    }

    readAloud.addEventListener('change', () => {
        localStorage.setItem('sentrix-analyst-read-aloud', String(readAloud.checked));
        if (!readAloud.checked && 'speechSynthesis' in window) {
            window.speechSynthesis.cancel();
            stopAudio.disabled = true;
        }
    });

    stopAudio.addEventListener('click', () => {
        if ('speechSynthesis' in window) window.speechSynthesis.cancel();
        stopAudio.disabled = true;
    });

    const SpeechRecognition = window.SpeechRecognition || window.webkitSpeechRecognition;
    if (!SpeechRecognition) {
        micStart.disabled = true;
        micStatus.textContent = 'Voice input is not supported in this browser. You can type normally.';
    } else {
        micStart.addEventListener('click', () => {
            if (recognition) return;
            recognition = new SpeechRecognition();
            recognition.continuous = false;
            recognition.interimResults = true;
            recognition.maxAlternatives = 1;
            recognition.lang = navigator.language || 'en-US';
            micInitialValue = input.value;
            micFailed = false;
            let finalTranscript = '';
            micStatus.textContent = 'Requesting microphone permission…';

            recognition.onstart = () => {
                micStart.disabled = true;
                micStop.hidden = false;
                micStatus.textContent = 'Listening. Speak now; your audio is not stored by SENTRIX.';
            };
            recognition.onresult = (event) => {
                let interimTranscript = '';
                for (let index = event.resultIndex; index < event.results.length; index += 1) {
                    const transcript = event.results[index][0].transcript;
                    if (event.results[index].isFinal) finalTranscript += transcript;
                    else interimTranscript += transcript;
                }
                const spokenText = (finalTranscript + interimTranscript).trim();
                input.value = [micInitialValue.trim(), spokenText].filter(Boolean).join(' ');
            };
            recognition.onerror = (event) => {
                micFailed = true;
                const messagesByError = {
                    'not-allowed': 'Microphone permission was denied. Allow microphone access in your browser to use voice input.',
                    'service-not-allowed': 'The browser speech-recognition service is not allowed.',
                    'audio-capture': 'No microphone is available. Connect a microphone or type your message.',
                    'no-speech': 'No speech was detected. Try again or type your message.',
                    network: 'Speech recognition could not connect. Try again or type your message.',
                    aborted: 'Voice input was cancelled.',
                };
                micStatus.textContent = messagesByError[event.error] || 'Voice input failed. You can type your message instead.';
            };
            recognition.onend = () => {
                recognition = null;
                micStart.disabled = false;
                micStop.hidden = true;
                input.focus();
                if (!micFailed) {
                    micStatus.textContent = finalTranscript.trim()
                        ? 'Transcription ready. Review or edit it, then press Send.'
                        : 'Listening stopped. You can try again or type your message.';
                }
            };

            try {
                recognition.start();
            } catch (error) {
                recognition = null;
                micStart.disabled = false;
                micStatus.textContent = 'Voice input could not start. Check browser microphone permission and try again.';
            }
        });

        micStop.addEventListener('click', () => {
            if (recognition) recognition.stop();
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
            if (readAloud.checked) speak(payload.reply);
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
