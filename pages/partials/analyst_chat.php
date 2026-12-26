<section class="card panel analyst-chat" aria-labelledby="analystChatTitle">
    <div class="panel-header">
        <div>
            <span class="eyebrow">Operational guidance</span>
            <h2 id="analystChatTitle">SENTRIX AI Analyst</h2>
        </div>
        <span class="status-pill online">Context-aware</span>
    </div>
    <p class="analyst-chat-intro">Ask about response steps, verification, or escalation. Recommendations support operator judgment and do not replace site procedures.</p>
    <div class="analyst-chat-messages" id="analystChatMessages" role="log" aria-live="polite" aria-relevant="additions">
        <div class="analyst-message assistant">I can help clarify the selected incident, outline immediate checks, and draft an escalation for your security lead.</div>
    </div>
    <div class="analyst-audio-controls">
        <label><input type="checkbox" id="analystReadAloud"> Read responses aloud</label>
        <button class="text-button" type="button" id="analystStopAudio" disabled>Stop audio</button>
        <small>Uses your browser's local speech synthesis; audio is not sent to SENTRIX.</small>
    </div>
    <div class="analyst-prompts" aria-label="Suggested questions">
        <button type="button" class="analyst-prompt">What immediate containment steps should we take?</button>
        <button type="button" class="analyst-prompt">Could this be a false positive?</button>
        <button type="button" class="analyst-prompt">Draft an escalation for the security lead.</button>
    </div>
    <form class="analyst-chat-form" id="analystChatForm" data-analyst-chat-form>
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(sentrixCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="context" value="">
        <input type="hidden" name="alert_id" value="">
        <input type="hidden" name="history" value="[]">
        <label class="sr-only" for="analystChatInput">Ask the security analyst</label>
        <div class="analyst-input-group">
            <textarea id="analystChatInput" name="message" rows="2" maxlength="2000" placeholder="Ask a follow-up about this incident…" required></textarea>
            <div class="analyst-voice-controls">
                <button class="analyst-mic-button" type="button" id="analystMicStart" aria-label="Start voice input" title="Start voice input">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="2" width="6" height="13" rx="3"></rect><path d="M5 10v2a7 7 0 0 0 14 0v-2M12 19v3M8 22h8"></path></svg>
                </button>
                <button class="analyst-mic-button analyst-mic-stop" type="button" id="analystMicStop" aria-label="Stop voice input" title="Stop listening" hidden>Stop</button>
                <span class="analyst-mic-status" id="analystMicStatus" role="status" aria-live="polite"></span>
            </div>
        </div>
        <button class="button primary" type="submit"><span>Send</span></button>
    </form>
    <p class="analyst-chat-status" id="analystChatStatus" role="status" aria-live="polite"></p>
</section>
