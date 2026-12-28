<?php
/**
 * Standalone regression test for issue #18 (no PHPUnit / Neos bootstrap needed).
 *
 * Run: php Tests/ErrorMessageExtractionTest.php
 * Exits 0 when all cases pass, 1 otherwise.
 *
 * The old code in CleverReachApiService::callUri() did:
 *   $decodedResponse['error']['message']
 * which throws "Cannot access offset of type string on string" (TypeError)
 * when the API returns e.g. {"error": "Invalid credentials"}.
 */
declare(strict_types=1);

require __DIR__ . '/../Classes/Domain/Service/CleverReachApiService.php';

use KaufmannDigital\CleverReach\Domain\Service\CleverReachApiService;

$cases = [
    // Reported shape: error is a plain string.
    [['error' => 'Invalid credentials'], 'Invalid credentials'],
    // Existing shape: error is an array with a message.
    [['error' => ['message' => 'Not found']], 'Not found'],
    // No error key / undecodable body (json_decode returns null).
    [[], 'No error message given'],
    [null, 'No error message given'],
    // Error array without a usable message must not crash either.
    [['error' => ['code' => 401]], 'No error message given'],
    [['error' => ''], 'No error message given'],
];

$failures = 0;
foreach ($cases as $i => [$input, $expected]) {
    try {
        $actual = CleverReachApiService::extractErrorMessage($input);
    } catch (Throwable $e) {
        echo "FAIL #$i: threw " . get_class($e) . ': ' . $e->getMessage() . "\n";
        $failures++;
        continue;
    }
    if ($actual === $expected) {
        echo "PASS #$i: " . var_export($actual, true) . "\n";
    } else {
        echo "FAIL #$i: expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n";
        $failures++;
    }
}

exit($failures === 0 ? 0 : 1);
