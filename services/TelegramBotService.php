<?php

declare(strict_types=1);

final class TelegramBotService
{
    private string $botToken;

    public function __construct()
    {
        $this->botToken = trim(getenv('TELEGRAM_BOT_TOKEN') ?: '');
        if ($this->botToken === '') {
            throw new RuntimeException('Telegram bot settings are incomplete.');
        }
    }

    public function sendAlert(string $chatId, string $message, ?string $photoUrl = null): string
    {
        if (!preg_match('/^-?[1-9][0-9]{0,19}$/D', $chatId)) {
            throw new InvalidArgumentException('The Telegram chat ID is invalid.');
        }

        $method = $photoUrl === null ? 'sendMessage' : 'sendPhoto';
        $payload = ['chat_id' => $chatId];
        if ($photoUrl === null) {
            $payload['text'] = mb_substr($message, 0, 4096);
            $payload['disable_web_page_preview'] = true;
        } else {
            $payload['photo'] = $photoUrl;
            $payload['caption'] = mb_substr($message, 0, 1024);
        }

        $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            throw new RuntimeException('The Telegram message could not be prepared.');
        }

        $curl = curl_init('https://api.telegram.org/bot' . $this->botToken . '/' . $method);
        if ($curl === false) {
            throw new RuntimeException('The Telegram request could not be initialized.');
        }

        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ]);
        $responseBody = curl_exec($curl);
        $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $transportFailed = $responseBody === false;
        curl_close($curl);

        if ($transportFailed) {
            error_log('SENTRIX Telegram request failed: transport error');
            throw new RuntimeException('Telegram delivery failed due to a connection error.');
        }

        $response = json_decode($responseBody, true);
        if ($httpStatus < 200 || $httpStatus >= 300 || !is_array($response) || ($response['ok'] ?? false) !== true) {
            error_log('SENTRIX Telegram request failed with HTTP ' . $httpStatus);
            throw new RuntimeException('Telegram rejected the notification.');
        }

        $messageId = $response['result']['message_id'] ?? null;
        if (!is_int($messageId) && !is_string($messageId)) {
            error_log('SENTRIX Telegram response did not contain a message ID');
            throw new RuntimeException('Telegram returned an invalid response.');
        }

        return (string) $messageId;
    }
}
