<?php

declare(strict_types=1);

final class FaceRecognitionService
{
    private string $baseUrl;
    private string $serviceToken;

    public function __construct()
    {
        $this->baseUrl = rtrim(trim(getenv('FACE_SERVICE_URL') ?: 'http://127.0.0.1:8765'), '/');
        $this->serviceToken = trim(getenv('FACE_SERVICE_TOKEN') ?: '');

        $parts = parse_url($this->baseUrl);
        if (
            !is_array($parts)
            || ($parts['scheme'] ?? '') !== 'http'
            || !in_array($parts['host'] ?? '', ['127.0.0.1', 'localhost', '::1'], true)
            || $this->serviceToken === ''
        ) {
            throw new RuntimeException('The local face service is not configured securely.');
        }
    }

    public function createEmbedding(string $imagePath): array
    {
        if (!is_file($imagePath) || !is_readable($imagePath)) {
            throw new InvalidArgumentException('The uploaded image could not be read.');
        }

        $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($imagePath);
        if (!in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new UnexpectedValueException('Only JPEG, PNG and WebP images are supported.');
        }
        $dimensions = @getimagesize($imagePath);
        $imageTypes = [
            'image/jpeg' => IMAGETYPE_JPEG,
            'image/png' => IMAGETYPE_PNG,
            'image/webp' => IMAGETYPE_WEBP,
        ];
        if (
            !is_array($dimensions)
            || !isset($dimensions[0], $dimensions[1])
            || ($dimensions[2] ?? null) !== $imageTypes[$mimeType]
            || (int) $dimensions[0] < 1
            || (int) $dimensions[1] < 1
            || (int) $dimensions[0] * (int) $dimensions[1] > 16_000_000
        ) {
            throw new LengthException('The face image dimensions are invalid or too large.');
        }

        $curl = curl_init($this->baseUrl . '/embed');
        if ($curl === false) {
            throw new RuntimeException('The local face service request could not be initialized.');
        }

        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => [
                'image' => new CURLFile($imagePath, $mimeType, 'face-image'),
            ],
            CURLOPT_HTTPHEADER => [
                'X-Sentrix-Service-Token: ' . $this->serviceToken,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 20,
        ]);
        $responseBody = curl_exec($curl);
        $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $transportFailed = $responseBody === false;
        curl_close($curl);

        if ($transportFailed) {
            error_log('SENTRIX local face service request failed: transport error');
            throw new RuntimeException('The local face recognition service is unavailable.');
        }

        $response = json_decode($responseBody, true);
        if ($httpStatus >= 400) {
            $detail = is_array($response) ? ($response['detail'] ?? null) : null;
            if ($httpStatus === 401 || $httpStatus === 503) {
                error_log('SENTRIX local face service returned HTTP ' . $httpStatus);
                throw new RuntimeException('The local face recognition service is not ready.');
            }
            throw new UnexpectedValueException(
                is_string($detail) ? $detail : 'The face service rejected the uploaded image.'
            );
        }
        if (!is_array($response) || !is_string($response['status'] ?? null)) {
            error_log('SENTRIX local face service returned an invalid response');
            throw new RuntimeException('The local face recognition service returned an invalid response.');
        }

        if ($response['status'] !== 'ok') {
            return ['status' => $response['status']];
        }

        $embedding = $response['embedding'] ?? null;
        if (
            !is_array($embedding)
            || count($embedding) !== 128
            || array_filter(
                $embedding,
                static fn ($value): bool => !is_numeric($value) || !is_finite((float) $value)
            )
        ) {
            error_log('SENTRIX local face service returned an invalid embedding');
            throw new RuntimeException('The local face recognition service returned an invalid embedding.');
        }

        return ['status' => 'ok', 'embedding' => array_map('floatval', $embedding)];
    }
}

function sentrixFaceEncryptionKey(): string
{
    $encodedKey = trim(getenv('FACE_TEMPLATE_ENCRYPTION_KEY') ?: '');
    $key = base64_decode($encodedKey, true);
    if (!is_string($key) || strlen($key) !== 32) {
        throw new RuntimeException('The face template encryption key is not configured.');
    }

    return $key;
}

function sentrixEncryptFaceEmbedding(array $embedding): array
{
    $plaintext = json_encode($embedding, JSON_THROW_ON_ERROR);
    $nonce = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt(
        $plaintext,
        'aes-256-gcm',
        sentrixFaceEncryptionKey(),
        OPENSSL_RAW_DATA,
        $nonce,
        $tag,
        '',
        16
    );
    if (!is_string($ciphertext) || strlen($tag) !== 16) {
        throw new RuntimeException('The face template could not be encrypted.');
    }

    return ['ciphertext' => $ciphertext, 'nonce' => $nonce, 'tag' => $tag];
}

function sentrixDecryptFaceEmbedding(string $ciphertext, string $nonce, string $tag): array
{
    $plaintext = openssl_decrypt(
        $ciphertext,
        'aes-256-gcm',
        sentrixFaceEncryptionKey(),
        OPENSSL_RAW_DATA,
        $nonce,
        $tag
    );
    if (!is_string($plaintext)) {
        throw new RuntimeException('A stored face template could not be decrypted.');
    }

    $embedding = json_decode($plaintext, true, 512, JSON_THROW_ON_ERROR);
    if (
        !is_array($embedding)
        || count($embedding) !== 128
        || array_filter(
            $embedding,
            static fn ($value): bool => !is_numeric($value) || !is_finite((float) $value)
        )
    ) {
        throw new RuntimeException('A stored face template is invalid.');
    }

    return array_map('floatval', $embedding);
}

function sentrixCompareFaceEmbedding(PDO $pdo, int $propertyId, array $embedding): array
{
    $profiles = SentrixDatabase::fetchAll(
        $pdo,
        'SELECT id, encrypted_embedding, embedding_nonce, embedding_tag
         FROM face_profiles WHERE property_id = ? ORDER BY id',
        [$propertyId]
    );
    $thresholdValue = getenv('FACE_MATCH_THRESHOLD');
    if ($thresholdValue === false || trim($thresholdValue) === '') {
        throw new RuntimeException('FACE_MATCH_THRESHOLD must be calibrated and explicitly configured.');
    }
    $threshold = filter_var($thresholdValue, FILTER_VALIDATE_FLOAT);
    if ($threshold === false || $threshold < 0 || $threshold > 1) {
        throw new RuntimeException('FACE_MATCH_THRESHOLD must be a number from 0 to 1.');
    }

    $best = null;
    $secondBestScore = -1.0;
    foreach ($profiles as $profile) {
        $stored = sentrixDecryptFaceEmbedding(
            (string) $profile['encrypted_embedding'],
            (string) $profile['embedding_nonce'],
            (string) $profile['embedding_tag']
        );
        $dot = 0.0;
        $leftNorm = 0.0;
        $rightNorm = 0.0;
        foreach ($embedding as $index => $value) {
            $leftValue = (float) $value;
            $rightValue = $stored[$index];
            $dot += $leftValue * $rightValue;
            $leftNorm += $leftValue * $leftValue;
            $rightNorm += $rightValue * $rightValue;
        }
        if ($leftNorm <= 0 || $rightNorm <= 0) {
            throw new RuntimeException('A face template has an invalid vector norm.');
        }

        $score = $dot / sqrt($leftNorm * $rightNorm);
        if ($best === null || $score > $best['score']) {
            if ($best !== null) {
                $secondBestScore = $best['score'];
            }
            $best = [
                'id' => (int) $profile['id'],
                'score' => $score,
            ];
        } elseif ($score > $secondBestScore) {
            $secondBestScore = $score;
        }
    }

    if ($best === null || $best['score'] < $threshold) {
        return ['status' => 'unknown'];
    }
    if ($best['score'] - $secondBestScore < 0.02) {
        return ['status' => 'ambiguous'];
    }

    return [
        'status' => 'recognized',
        'profile_id' => $best['id'],
    ];
}
