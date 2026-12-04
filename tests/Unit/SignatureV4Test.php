<?php

declare(strict_types=1);

use Logward\Destinations\Aws\AwsCredentials;
use Logward\Destinations\Aws\SignatureV4;

/*
 * Expected signatures come from botocore 1.44 (Amazon's own signer) for the
 * same inputs; the IAM case is also the example in AWS's SigV4 documentation.
 */
it('signs like AWS does', function (array $case, string $expected): void {
    $time = (new DateTimeImmutable($case['time'], new DateTimeZone('UTC')))->getTimestamp();

    $headers = (new SignatureV4($case['service'], $case['region']))->sign(
        $case['method'],
        $case['url'],
        $case['headers'],
        $case['body'],
        new AwsCredentials($case['key'], $case['secret'], $case['token']),
        $time,
    );

    expect($headers['Authorization'])->toBe($expected)
        ->and($headers['X-Amz-Date'])->toBe(gmdate('Ymd\THis\Z', $time))
        ->and($headers)->not->toHaveKey('Host');
})->with([
    'CloudWatch PutLogEvents' => [
        ['method' => 'POST', 'url' => 'https://logs.eu-west-1.amazonaws.com/', 'headers' => ['Content-Type' => 'application/x-amz-json-1.1', 'X-Amz-Target' => 'Logs_20140328.PutLogEvents'], 'body' => '{"logGroupName":"app","logStreamName":"web-1","logEvents":[{"timestamp":1796378400000,"message":"{\"level\":\"info\"}"}]}', 'key' => 'AKIDEXAMPLE', 'secret' => 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', 'token' => null, 'region' => 'eu-west-1', 'service' => 'logs', 'time' => '2026-12-04 10:00:00'],
        'AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/20261204/eu-west-1/logs/aws4_request, SignedHeaders=content-type;host;x-amz-date;x-amz-target, Signature=31287389b437de4d47fa7630e150cc08a52bbc80765b287679b8a3a67575b37f',
    ],
    'temporary credentials' => [
        ['method' => 'POST', 'url' => 'https://logs.us-east-1.amazonaws.com/', 'headers' => ['Content-Type' => 'application/x-amz-json-1.1', 'X-Amz-Target' => 'Logs_20140328.CreateLogStream'], 'body' => '{"logGroupName":"app","logStreamName":"a b"}', 'key' => 'ASIAEXAMPLE', 'secret' => 'secret/with+chars', 'token' => 'FwoGZXIvYXdzEXAMPLETOKEN==', 'region' => 'us-east-1', 'service' => 'logs', 'time' => '2026-12-04 23:59:59'],
        'AWS4-HMAC-SHA256 Credential=ASIAEXAMPLE/20261204/us-east-1/logs/aws4_request, SignedHeaders=content-type;host;x-amz-date;x-amz-security-token;x-amz-target, Signature=9b23a3fc66d4119eb40db6c4753fb85271676ec2f8bc2e519e5ac505a84659ee',
    ],
    'AWS documentation example' => [
        ['method' => 'GET', 'url' => 'https://iam.amazonaws.com/?Action=ListUsers&Version=2010-05-08', 'headers' => ['Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8'], 'body' => '', 'key' => 'AKIDEXAMPLE', 'secret' => 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', 'token' => null, 'region' => 'us-east-1', 'service' => 'iam', 'time' => '2015-08-30 12:36:00'],
        'AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/20150830/us-east-1/iam/aws4_request, SignedHeaders=content-type;host;x-amz-date, Signature=5d672d79c15b13162d9279b0855cfba6789a8edb4c82c400e06b5924a6f2b5d7',
    ],
]);

it('hides secrets from dumps', function (): void {
    $dump = print_r(new AwsCredentials('AKID', 'top-secret', 'session-token'), true);

    expect($dump)->not->toContain('top-secret')
        ->and($dump)->not->toContain('session-token');
});
