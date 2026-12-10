<?php

declare(strict_types=1);

final class GroqApiException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly int $httpStatus = 0,
        private readonly string $providerError = ''
    ) {
        parent::__construct($message);
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getProviderError(): string
    {
        return $this->providerError;
    }
}

final class GroqService
{
    private string $apiKey;
    private string $baseUrl;
    private string $chatModel;
    private string $visionModel;

    public function __construct(
        ?string $apiKey = null,
        ?string $baseUrl = null,
        ?string $chatModel = null,
        ?string $visionModel = null
    ) {
        $this->apiKey = trim($apiKey ?? (getenv('GROQ_API_KEY') ?: ''));
        $this->baseUrl = rtrim(
            trim($baseUrl ?? (getenv('GROQ_API_BASE_URL') ?: 'https://api.groq.com/openai/v1/chat/completions')),
            '/'
        );
        $this->chatModel = trim($chatModel ?? (getenv('GROQ_CHAT_MODEL') ?: 'openai/gpt-oss-20b'));
        $this->visionModel = trim($visionModel ?? (getenv('GROQ_VISION_MODEL') ?: 'qwen/qwen3.8-27b'));

        if ($this->apiKey === '') {
            throw new GroqApiException('Groq credentials are not configured.', 0, 'GROQ_API_KEY is missing');
        }
    }

    public function chat(string $message, string $context, array $history = []): array
    {
        $systemPrompt = <<<'PROMPT'
You are the SENTRIX AI Security Analyst supporting physical security operators.
Keep answers concise, practical, and specific to the provided incident context.
Structure responses with an assessment, immediate actions, and escalation guidance when relevant.
Separate observed facts from possibilities, acknowledge uncertainty, and recommend human verification.
For ESP32-CAM images triggered by a PIR motion sensor, distinguish visible people, vehicles, animals, and likely false triggers such as lighting or foliage. Motion alone does not confirm a person or intrusion. Give an evidence-based severity and recommended action, and defer final alert severity to configured property rules.
Do not identify people, infer intent or criminality, or present image observations as verified incidents.
Do not provide instructions for harming people or bypassing security controls.
PROMPT;

        $messages = [['role' => 'system', 'content' => $systemPrompt]];
        foreach ($history as $turn) {
            $role = ($turn['role'] ?? null) === 'assistant' ? 'assistant' : 'user';
            $content = trim((string) ($turn['content'] ?? ''));
            if ($content !== '') {
                $messages[] = ['role' => $role, 'content' => $content];
            }
        }
        $messages[] = [
            'role' => 'user',
            'content' => "Incident context:\n" . ($context !== '' ? $context : 'No incident context has been selected.')
                . "\n\nOperator question:\n" . $message,
        ];

        $response = $this->request($this->chatModel, $messages);
        $text = $this->messageContent($response);
        return [
            'model' => $this->chatModel,
            'status' => 'completed',
            'reply' => $text,
        ];
    }

    public function analyzeImage(string $absoluteImagePath, string $mimeType, ?string $base64Data = null): array
    {
        if (!is_file($absoluteImagePath) || !is_readable($absoluteImagePath)) {
            throw new InvalidArgumentException('The image file is unavailable.');
        }

        $allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];
        if (!in_array($mimeType, $allowedTypes, true)) {
            throw new UnexpectedValueException('Only JPEG, PNG and WebP images are supported.');
        }

        if ($base64Data === null) {
            $imageData = file_get_contents($absoluteImagePath);
            if ($imageData === false) {
                throw new RuntimeException('Unable to read the image file.');
            }
            $base64Data = base64_encode($imageData);
        }
        if ($base64Data === '') {
            throw new InvalidArgumentException('The image data is empty.');
        }

        $size = filesize($absoluteImagePath);
        if ($size === false || $size < 1 || $size > 10 * 1024 * 1024) {
            throw new LengthException('The image must be between 1 byte and 10 MB.');
        }

        $prompt = <<<'PROMPT'
You analyze captures from the SENTRIX physical security system, which uses an ESP32-CAM and a PIR motion sensor.
A PIR trigger means motion was detected, not that a person or intrusion is confirmed.
Analyze the supplied security camera image and return only a valid JSON object with this exact structure:
{
  "description": "plain-language scene description",
  "person_count": null,
  "detected_objects": [],
  "observations": []
}

Rules:
- person_count must be an integer or null.
- Do not identify or name people.
- Do not perform facial recognition.
- detected_objects must contain general object labels only.
- Do not generate confidence scores.
- In observations, identify visible evidence of people, vehicles, animals, or likely false triggers such as lighting, foliage, weather, or image artifacts.
- Suggest human verification and an evidence-based recommended action.
- Treat ambiguous motion or false triggers as low/informational unless property rules assign otherwise.
- Do not infer identity, intent, criminality, trespassing, or a verified intrusion from motion or an image alone.
PROMPT;

        $response = $this->request(
            $this->visionModel,
            [
                ['role' => 'system', 'content' => $prompt],
                [
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => 'Analyze this ESP32-CAM/PIR security capture.'],
                        [
                            'type' => 'image_url',
                            'image_url' => ['url' => 'data:' . $mimeType . ';base64,' . $base64Data],
                        ],
                    ],
                ],
            ],
            ['type' => 'json_object']
        );

        return [
            'model' => $this->visionModel,
            'status' => 'completed',
            'analysis' => $this->validateAndNormalizeText($this->messageContent($response)),
        ];
    }

    public function getChatModel(): string
    {
        return $this->chatModel;
    }

    public function getVisionModel(): string
    {
        return $this->visionModel;
    }

    private function endpoint(): string
    {
        if (str_ends_with($this->baseUrl, '/chat/completions')) {
            return $this->baseUrl;
        }
        if (str_ends_with($this->baseUrl, '/openai/v1')) {
            return $this->baseUrl . '/chat/completions';
        }
        if (str_ends_with($this->baseUrl, '/openai')) {
            return $this->baseUrl . '/v1/chat/completions';
        }
        return rtrim($this->baseUrl, '/') . '/chat/completions';
    }

    private function request(string $model, array $messages, ?array $responseFormat = null): array
    {
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'temperature' => $responseFormat === null ? 0.3 : 0.1,
            'max_tokens' => $responseFormat === null ? 700 : 800,
        ];
        if ($responseFormat !== null) {
            $payload['response_format'] = $responseFormat;
        }

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new GroqApiException('Unable to prepare the Groq request.', 0, 'Request JSON encoding failed');
        }

        $curl = curl_init($this->endpoint());
        if ($curl === false) {
            throw new GroqApiException('Unable to initialize the Groq connection.', 0, 'cURL initialization failed');
        }

        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $this->apiKey,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        ]);

        $body = curl_exec($curl);
        $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = $body === false ? curl_error($curl) : '';
        curl_close($curl);

        if ($body === false) {
            throw new GroqApiException(
                'Groq request failed due to a connection or timeout error.',
                0,
                $curlError !== '' ? $curlError : 'cURL transport error'
            );
        }

        if ($httpStatus < 200 || $httpStatus >= 300) {
            $errorResponse = json_decode($body, true);
            $providerError = is_array($errorResponse)
                ? (string) ($errorResponse['error']['message'] ?? 'Groq returned an error without details.')
                : 'Groq returned non-JSON error content.';
            throw new GroqApiException(
                'Groq rejected the request with HTTP ' . $httpStatus . '.',
                $httpStatus,
                substr($providerError, 0, 1000)
            );
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new GroqApiException('Groq returned malformed JSON.', $httpStatus, 'Response JSON could not be decoded');
        }

        return $decoded;
    }

    private function messageContent(array $response): string
    {
        $content = $response['choices'][0]['message']['content'] ?? null;
        if (is_string($content)) {
            $text = trim($content);
        } elseif (is_array($content)) {
            $text = '';
            foreach ($content as $part) {
                if (is_array($part) && is_string($part['text'] ?? null)) {
                    $text .= $part['text'];
                }
            }
            $text = trim($text);
        } else {
            $text = '';
        }

        if ($text === '') {
            throw new GroqApiException('Groq returned no usable response content.', 200, 'choices[0].message.content was empty');
        }
        return $text;
    }

    private function validateAndNormalizeText(string $text): array
    {
        $text = trim($text);
        if (str_starts_with($text, '```')) {
            $text = preg_replace('/^```(?:json)?\s*/i', '', $text);
            $text = preg_replace('/\s*```$/', '', $text);
        }

        $analysis = json_decode(trim($text), true);
        if (!is_array($analysis)) {
            throw new GroqApiException('Groq returned malformed vision JSON.', 200, 'Vision content was not valid JSON');
        }

        $personCount = $analysis['person_count'] ?? null;
        if (!is_int($personCount) && $personCount !== null) {
            $personCount = null;
        }
        $detectedObjects = is_array($analysis['detected_objects'] ?? null) ? $analysis['detected_objects'] : [];
        $observations = is_array($analysis['observations'] ?? null) ? $analysis['observations'] : [];

        return [
            'description' => isset($analysis['description']) && is_string($analysis['description'])
                ? substr($analysis['description'], 0, 2000)
                : 'No description was returned.',
            'person_count' => $personCount,
            'detected_objects' => array_slice(
                array_map(static fn (string $object): string => substr($object, 0, 120), array_filter($detectedObjects, 'is_string')),
                0,
                20
            ),
            'confidence_values' => null,
            'observations' => array_slice(
                array_map(static fn (string $observation): string => substr($observation, 0, 500), array_filter($observations, 'is_string')),
                0,
                8
            ),
        ];
    }
}
