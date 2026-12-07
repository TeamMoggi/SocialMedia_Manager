<?php

namespace Tests\Unit;

use App\Console\Commands\ServeCommand;
use PHPUnit\Framework\TestCase;

class ServeWebsitesTest extends TestCase
{
    public function test_starts_only_with_work_not_running_and_a_minute_passed(): void
    {
        $this->assertTrue(ServeCommand::shouldStartWebsites(hasWork: true, running: false, lastStart: 1000, now: 1060));
        $this->assertFalse(ServeCommand::shouldStartWebsites(hasWork: false, running: false, lastStart: 1000, now: 1060));
        $this->assertFalse(ServeCommand::shouldStartWebsites(hasWork: true, running: true, lastStart: 1000, now: 1060));
        $this->assertFalse(ServeCommand::shouldStartWebsites(hasWork: true, running: false, lastStart: 1000, now: 1059));
    }
}
