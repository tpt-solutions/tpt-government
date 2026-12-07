<?php
/**
 * Response for tests that keeps its output for inspection.
 *
 * The real Response::send() writes to the output and calls exit(0), which would end the test run.
 */

namespace TPT\Tests\Support;

use Core\Response;

class CapturingResponse extends Response
{
    public function send(): void
    {
        // Intentionally empty: tests read getContent() and getStatusCode().
    }
}
