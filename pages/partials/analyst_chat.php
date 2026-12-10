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
    <div class="analyst-prompts" aria-label="Suggested questions">
        <button type="button" class="analyst-prompt">What happened in the last 24 hours?</button>
        <button type="button" class="analyst-prompt">Are all cameras online?</button>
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
        <textarea id="analystChatInput" name="message" rows="2" maxlength="2000" placeholder="Ask a follow-up about this incident…" required></textarea>
        <div class="analyst-chat-actions">
            <select class="analyst-voice-lang" id="analystVoiceLang" aria-label="Voice language" hidden>
                <option value="en-KE">English</option>
                <option value="sw-KE">Kiswahili</option>
            </select>
            <button class="button secondary" type="button" id="analystMicButton" aria-pressed="false" hidden>🎤 Talk</button>
            <button class="button primary" type="submit"><span>Send</span></button>
        </div>
    </form>
    <p class="analyst-chat-status" id="analystChatStatus" role="status" aria-live="polite"></p>
</section>
