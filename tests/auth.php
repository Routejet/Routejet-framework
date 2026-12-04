<?php
declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use RouteJet\Http\Request;

$checks = 0;
function check(bool $condition, string $message): void
{
    global $checks;
    $checks++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$request = new Request('GET', '/x', server: ['REMOTE_ADDR' => '203.0.113.9']);
$withUser = $request->withAttribute('auth.claims', ['sub' => '7']);
check($request->attribute('auth.claims') === null, 'withAttribute must not mutate the original');
check($withUser->attribute('auth.claims') === ['sub' => '7'], 'attribute must be readable on the clone');
check($withUser->attribute('missing', 'd') === 'd', 'default must be returned');
check($request->ip() === '203.0.113.9' && (new Request('GET', '/'))->ip() === '', 'ip() reads REMOTE_ADDR');

echo "Passed {$checks} auth checks.\n";
