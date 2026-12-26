<?php

declare(strict_types=1);

final class WhatsAppCloudService
{
    private string $accessToken;
    private string $phoneNumberId;
    private string $apiVersion;
    private string $templateName;
    private string $templateLanguage;

    public function __construct()
    {
        $this->accessToken = trim(getenv('WHATSAPP_ACCESS_TOKEN') ?: '');
        $this->phoneNumberId = trim(getenv('WHATSAPP_PHONE_NUMBER_ID') ?: '');
        $this->apiVersion = trim(getenv('WHATSAPP_API_VERSION') ?: '');
        $this->templateName = trim(getenv('WHATSAPP_TEMPLATE_NAME') ?: '');
        $this->templateLanguage = trim(getenv('WHATSAPP_TEMPLATE_LANGUAGE') ?: 'en');

        if (
            $this->accessToken === ''
            || $this->phoneNumberId === ''
            || !preg_match('/^v[0-9]+\.[0-9]+$/', $this->apiVersion)
        ) {
            throw new RuntimeException('WhatsApp Cloud API settings are incomplete.');
        }
    }

    public function sendEvidenceTemplate(
        string $recipient,
        string $title,
        string $severity,
        string $property,
        string $description,
        string $evidenceUrl
    ): string {
        if (
            !preg_match('/^[a-z0-9_]+$/', $this->templateName)
            || $this->templateLanguage === ''
        ) {
            throw new RuntimeException('WhatsApp evidence template settings are incomplete.');
        }

        return $this->sendTemplate(
            $recipient,
            $title,
            $severity,
            $property,
            $description,
            $this->templateName,
            $this->templateLanguage,
            $evidenceUrl
        );
    }

    public function sendFaceAlertTemplate(
        string $recipient,
        string $title,
        string $severity,
        string $property,
        string $description
    ): string {
        $templateName = trim(getenv('WHATSAPP_FACE_TEMPLATE_NAME') ?: '');
        $templateLanguage = trim(getenv('WHATSAPP_FACE_TEMPLATE_LANGUAGE') ?: 'en');
        if (!preg_match('/^[a-z0-9_]+$/', $templateName) || $templateLanguage === '') {
            throw new RuntimeException('WhatsApp face alert template settings are incomplete.');
        }

        return $this->sendTemplate(
            $recipient,
            $title,
            $severity,
            $property,
            $description,
            $templateName,
            $templateLanguage,
            null
        );
    }

    private function sendTemplate(
        string $recipient,
        string $title,
        string $severity,
        string $property,
        string $description,
        string $templateName,
        string $templateLanguage,
        ?string $evidenceUrl
    ): string {
        if (!preg_match('/^\+[1-9][0-9]{7,14}$/', $recipient)) {
            throw new InvalidArgumentException('The WhatsApp recipient number is invalid.');
        }

        $components = [];
        if ($evidenceUrl !== null) {
            $components[] = [
                'type' => 'header',
                'parameters' => [
                    ['type' => 'image', 'image' => ['link' => $evidenceUrl]],
                ],
            ];
        }
        $components[] = [
            'type' => 'body',
            'parameters' => [
                ['type' => 'text', 'text' => mb_substr($title, 0, 180)],
                ['type' => 'text', 'text' => ucfirst($severity)],
                ['type' => 'text', 'text' => mb_substr($property, 0, 160)],
                ['type' => 'text', 'text' => mb_substr($description, 0, 700)],
            ],
        ];

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => ltrim($recipient, '+'),
            'type' => 'template',
            'template' => [
                'name' => $templateName,
                'language' => ['code' => $templateLanguage],
                'components' => $components,
            ],
        ];

        $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            throw new RuntimeException('The WhatsApp message could not be prepared.');
        }

        $url = sprintf(
            'https://graph.facebook.com/%s/%s/messages',
            $this->apiVersion,
            rawurlencode($this->phoneNumberId)
        );
        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException('The WhatsApp request could not be initialized.');
        }

        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->accessToken,
                'Content-Type: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ]);
        $responseBody = curl_exec($curl);
        $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $transportFailed = $responseBody === false;
        curl_close($curl);

        if ($transportFailed) {
            error_log('SENTRIX WhatsApp request failed: transport error');
            throw new RuntimeException('WhatsApp delivery failed due to a connection error.');
        }

        if ($httpStatus < 200 || $httpStatus >= 300) {
            error_log('SENTRIX WhatsApp request failed with HTTP ' . $httpStatus);
            throw new RuntimeException('WhatsApp rejected the notification.');
        }

        $response = json_decode($responseBody, true);
        $messageId = $response['messages'][0]['id'] ?? null;
        if (!is_string($messageId) || $messageId === '') {
            error_log('SENTRIX WhatsApp response did not contain a message ID');
            throw new RuntimeException('WhatsApp returned an invalid response.');
        }

        return $messageId;
    }
}
