<?php

declare(strict_types=1);

final class WhatsAppCloudException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly int $httpStatus = 0,
        private readonly ?string $providerCode = null
    ) {
        parent::__construct($message);
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getProviderCode(): ?string
    {
        return $this->providerCode;
    }
}

final class WhatsAppCloudService
{
    private string $accessToken;
    private string $phoneNumberId;
    private string $businessAccountId;
    private string $apiVersion;
    private string $templateName;
    private string $templateLanguage;
    private string $testRecipient;

    public function __construct()
    {
        $this->accessToken = trim(getenv('WHATSAPP_ACCESS_TOKEN') ?: '');
        $this->phoneNumberId = trim(getenv('WHATSAPP_PHONE_NUMBER_ID') ?: '');
        $this->businessAccountId = trim(getenv('WHATSAPP_BUSINESS_ACCOUNT_ID') ?: '');
        $this->apiVersion = trim(getenv('WHATSAPP_API_VERSION') ?: '');
        $this->templateName = trim(getenv('WHATSAPP_TEMPLATE_NAME') ?: '');
        $this->templateLanguage = trim(getenv('WHATSAPP_TEMPLATE_LANGUAGE') ?: 'en');
        $this->testRecipient = trim(getenv('WHATSAPP_RECIPIENT_NUMBER') ?: '');

        if (
            $this->accessToken === ''
            || !preg_match('/^[0-9]+$/', $this->phoneNumberId)
            || !preg_match('/^v[0-9]+\.[0-9]+$/', $this->apiVersion)
<<<<<<< HEAD
=======
            || ($this->businessAccountId !== '' && !preg_match('/^[0-9]+$/', $this->businessAccountId))
            || !preg_match('/^[a-z]{2,3}(?:_[A-Z]{2})?$/', $this->templateLanguage)
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
        ) {
            throw new WhatsAppCloudException('WhatsApp Cloud API configuration is incomplete or invalid.');
        }
    }

    public function validateConfiguration(): array
    {
        return self::environmentStatus();
    }

    public static function environmentStatus(): array
    {
        $missing = [];
        if (trim(getenv('WHATSAPP_ACCESS_TOKEN') ?: '') === '') {
            $missing[] = 'WHATSAPP_ACCESS_TOKEN';
        }
        if (!preg_match('/^[0-9]+$/', trim(getenv('WHATSAPP_PHONE_NUMBER_ID') ?: ''))) {
            $missing[] = 'WHATSAPP_PHONE_NUMBER_ID';
        }
        if (!preg_match('/^v[0-9]+\.[0-9]+$/', trim(getenv('WHATSAPP_API_VERSION') ?: ''))) {
            $missing[] = 'WHATSAPP_API_VERSION';
        }
        if (!preg_match('/^[0-9]+$/', trim(getenv('WHATSAPP_BUSINESS_ACCOUNT_ID') ?: ''))) {
            $missing[] = 'WHATSAPP_BUSINESS_ACCOUNT_ID';
        }
        $recipient = trim(getenv('WHATSAPP_RECIPIENT_NUMBER') ?: '');
        if ($recipient === '' || !self::isValidRecipient($recipient)) {
            $missing[] = 'WHATSAPP_RECIPIENT_NUMBER';
        }
        $templateMissing = [];
        $templateName = trim(getenv('WHATSAPP_TEMPLATE_NAME') ?: '');
        if (!preg_match('/^[a-z0-9_]+$/', $templateName)) {
            $templateMissing[] = 'WHATSAPP_TEMPLATE_NAME';
        }
        $templateLanguage = trim(getenv('WHATSAPP_TEMPLATE_LANGUAGE') ?: 'en');
        if (!preg_match('/^[a-z]{2,3}(?:_[A-Z]{2})?$/', $templateLanguage)) {
            $templateMissing[] = 'WHATSAPP_TEMPLATE_LANGUAGE';
        }

        return [
            'valid' => !$missing,
            'missing' => $missing,
            'alert_template_valid' => !$templateMissing,
            'alert_template_missing' => $templateMissing,
        ];
    }

    public function validateConnectivity(): array
    {
        return $this->request(
            'GET',
            $this->phoneNumberEndpoint() . '?fields=id,verified_name'
        );
    }

    public function sendConfiguredHelloWorld(): string
    {
        if (!self::isValidRecipient($this->testRecipient)) {
            throw new WhatsAppCloudException('WHATSAPP_RECIPIENT_NUMBER is missing or invalid.');
        }

        return $this->sendHelloWorld($this->testRecipient);
    }

    public function sendHelloWorld(string $recipient): string
    {
        return $this->sendTemplate($recipient, 'hello_world', 'en_US');
    }

    public function sendEvidenceTemplate(
        string $recipient,
        string $title,
        string $severity,
        string $property,
        string $description,
        string $evidenceUrl,
        string $cameraName,
        string $location,
        string $occurredAt,
        string $whyItMatters,
        string $recommendedAction
    ): string {
<<<<<<< HEAD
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
=======
        $this->validateRecipient($recipient);
        foreach ([
            'Event title' => [$title, 180],
            'Severity' => [$severity, 40],
            'Property' => [$property, 160],
            'Observation' => [$description, 700],
            'Camera name' => [$cameraName, 160],
            'Location' => [$location, 160],
            'Event time' => [$occurredAt, 80],
            'Event explanation' => [$whyItMatters, 300],
            'Recommended action' => [$recommendedAction, 300],
        ] as $label => [$value, $maximumLength]) {
            $this->validateText($value, $label, $maximumLength);
        }
        if ($evidenceUrl !== '') {
            $parts = parse_url($evidenceUrl);
            if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
                throw new InvalidArgumentException('Evidence links must use HTTPS.');
            }
        }
        if ($this->templateName === '') {
            throw new WhatsAppCloudException('WHATSAPP_TEMPLATE_NAME is required for security alerts.');
        }

        $parameters = [
            sprintf('SENTRIX AI · %s · %s · %s', $title, ucfirst($severity), $occurredAt),
            sprintf('%s · %s · %s', $cameraName, $location, $property),
            sprintf('%s Why this matters: %s', $description, $whyItMatters),
            sprintf(
                'Recommended action: %s Evidence: %s',
                $recommendedAction,
                $evidenceUrl !== '' ? $evidenceUrl : 'Not available'
            ),
        ];
        foreach ($parameters as &$parameter) {
            $parameter = mb_substr($parameter, 0, 1024);
        }
        unset($parameter);

        $components = [[
            'type' => 'body',
            'parameters' => array_map(
                static fn (string $text): array => ['type' => 'text', 'text' => $text],
                $parameters
            ),
        ]];

        return $this->sendTemplate(
            $recipient,
            $this->templateName,
            $this->templateLanguage,
            $components
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
        );
    }

    private function sendTemplate(
        string $recipient,
<<<<<<< HEAD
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
=======
        string $templateName,
        string $language,
        array $components = []
    ): string {
        $this->validateRecipient($recipient);
        if (!preg_match('/^[a-z0-9_]+$/', $templateName) || $language === '') {
            throw new InvalidArgumentException('The approved WhatsApp template configuration is invalid.');
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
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
<<<<<<< HEAD
                'language' => ['code' => $templateLanguage],
                'components' => $components,
=======
                'language' => ['code' => $language],
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
            ],
        ];
        if ($components) {
            $payload['template']['components'] = $components;
        }

        $response = $this->request('POST', $this->endpoint(), $payload);
        $messageId = $response['messages'][0]['id'] ?? null;
        if (!is_string($messageId) || $messageId === '') {
            throw new WhatsAppCloudException('Meta returned no message acceptance ID.');
        }

        return $messageId;
    }

    private function request(string $method, string $url, ?array $payload = null): array
    {
        $curl = curl_init($url);
        if ($curl === false) {
            throw new WhatsAppCloudException('WhatsApp request initialization failed.');
        }

        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->accessToken,
                'Content-Type: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ];
        if ($payload !== null) {
            $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($body === false) {
                curl_close($curl);
                throw new WhatsAppCloudException('WhatsApp request could not be encoded.');
            }
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($curl, $options);
        $responseBody = curl_exec($curl);
        $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $transportFailed = $responseBody === false;
        curl_close($curl);

        if ($transportFailed) {
            throw new WhatsAppCloudException('WhatsApp request failed due to a network or timeout error.');
        }

        $response = json_decode($responseBody, true);
        if ($httpStatus < 200 || $httpStatus >= 300) {
            $error = is_array($response) ? ($response['error'] ?? []) : [];
            $code = isset($error['code']) ? (string) $error['code'] : null;
            $message = is_string($error['message'] ?? null) ? $error['message'] : 'Meta returned an API error.';
            throw new WhatsAppCloudException(
                $this->sanitizeProviderError($message),
                $httpStatus,
                $code
            );
        }
        if (!is_array($response)) {
            throw new WhatsAppCloudException('Meta returned an invalid JSON response.', $httpStatus);
        }

        return $response;
    }

    private function endpoint(): string
    {
        return sprintf(
            'https://graph.facebook.com/%s/%s/messages',
            $this->apiVersion,
            rawurlencode($this->phoneNumberId)
        );
    }

    private function phoneNumberEndpoint(): string
    {
        return sprintf(
            'https://graph.facebook.com/%s/%s',
            $this->apiVersion,
            rawurlencode($this->phoneNumberId)
        );
    }

    private function validateRecipient(string $recipient): void
    {
        if (!self::isValidRecipient($recipient)) {
            throw new InvalidArgumentException('The WhatsApp recipient must be a valid E.164 phone number.');
        }
    }

    private function validateText(string $value, string $label, int $maximumLength): void
    {
        if (
            trim($value) === ''
            || mb_strlen($value) > $maximumLength
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', $value)
        ) {
            throw new InvalidArgumentException($label . ' is empty or invalid.');
        }
    }

    private function sanitizeProviderError(string $message): string
    {
        $message = preg_replace('/Bearer\s+\S+/i', 'Bearer [redacted]', $message) ?? '';
        $message = str_replace($this->accessToken, '[redacted]', $message);
        return mb_substr($message, 0, 500);
    }

    private static function isValidRecipient(string $recipient): bool
    {
        return preg_match('/^\+[1-9][0-9]{7,14}$/', $recipient) === 1;
    }
}
