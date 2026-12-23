<?php
declare(strict_types=1);

namespace Marketing\Test\TestSuite;

use Cake\Http\TestSuite\HttpClientTrait;
use OpenSSLAsymmetricKey;

/**
 * Sign local SNS fixtures and serve the corresponding certificate without contacting AWS.
 */
trait SignedSnsTrait
{
    use HttpClientTrait;

    private const TOPIC = 'arn:aws:sns:eu-central-1:123456789012:marketing';
    private const CERT_URL = 'https://sns.eu-central-1.amazonaws.com/SimpleNotificationService-test.pem';
    private OpenSSLAsymmetricKey $snsKey;

    /**
     * @return void
     */
    private function mockSnsCertificate(): void
    {
        $config = tempnam(TMP, 'sns');
        try {
            file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n");
            $options = ['config' => $config, 'private_key_bits' => 2048, 'digest_alg' => 'sha256'];
            $this->snsKey = openssl_pkey_new($options);
            $csr = openssl_csr_new(['commonName' => 'sns.eu-central-1.amazonaws.com'], $this->snsKey, $options);
            $cert = openssl_csr_sign($csr, null, $this->snsKey, 1, $options);
            $this->assertTrue(openssl_x509_export($cert, $pem));
            $this->mockClientGet(self::CERT_URL, $this->newClientResponse(body: $pem));
        } finally {
            unlink($config);
        }
    }

    /**
     * @param array<string, string> $fields Notification or confirmation fields.
     * @return array<string, string>
     */
    private function signedSns(array $fields): array
    {
        $fields += [
            'Type' => 'Notification',
            'TopicArn' => self::TOPIC,
            'MessageId' => '12345678-0000-0000-0000-123456789012',
            'Timestamp' => '2026-12-01T10:00:00.000Z',
        ];
        ksort($fields);
        $content = '';
        foreach ($fields as $name => $value) {
            $content .= "$name\n$value\n";
        }
        $version = $fields['Type'] === 'Notification' ? '2' : '1';
        $algorithm = $version === '2' ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1;
        $this->assertTrue(openssl_sign($content, $signature, $this->snsKey, $algorithm));

        return $fields + [
            'SigningCertURL' => self::CERT_URL,
            'SignatureVersion' => $version,
            'Signature' => base64_encode($signature),
        ];
    }
}
