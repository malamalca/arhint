<?php
declare(strict_types=1);

namespace Marketing\Test\TestCase\Lib;

use Cake\TestSuite\TestCase;
use DateTimeImmutable;
use DateTimeZone;
use Marketing\Lib\AwsSigV4;

/**
 * Signature of the example request in the AWS documentation (IAM ListUsers).
 */
class AwsSigV4Test extends TestCase
{
    /**
     * @return void
     */
    public function testDocumentationExample(): void
    {
        $headers = AwsSigV4::sign(
            'GET',
            'https://iam.amazonaws.com/?Action=ListUsers&Version=2010-05-08',
            ['Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8'],
            '',
            'us-east-1',
            'iam',
            'AKIDEXAMPLE',
            'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY',
            new DateTimeImmutable('2015-08-30 12:36:00', new DateTimeZone('UTC')),
        );

        $this->assertSame('20150830T123600Z', $headers['X-Amz-Date']);
        $this->assertSame(
            'AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/20150830/us-east-1/iam/aws4_request, '
            . 'SignedHeaders=content-type;host;x-amz-date, '
            . 'Signature=5d672d79c15b13162d9279b0855cfba6789a8edb4c82c400e06b5924a6f2b5d7',
            $headers['Authorization'],
        );
    }
}
