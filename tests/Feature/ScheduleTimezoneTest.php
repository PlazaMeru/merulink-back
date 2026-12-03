<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class ScheduleTimezoneTest extends TestCase
{
    public function test_scheduled_commands_run_on_hotel_local_time(): void
    {
        $events = app(Schedule::class)->events();

        $this->assertNotEmpty($events);

        foreach ($events as $event) {
            $this->assertSame(
                'America/Caracas',
                (string) $event->timezone,
                "Scheduled command [{$event->command}] must be evaluated on hotel local time."
            );
        }
    }
}
