<?php

namespace Tests\Feature;

use App\Models\DecreedHoliday;
use App\Services\GoogleCalendarService;
use App\Services\HolidayService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HolidayServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Sin acceso a internet: Google Calendar no devuelve feriados rotativos
        $this->mock(GoogleCalendarService::class, fn ($mock) => $mock->shouldReceive('fetchHolidays')->andReturn([]));
    }

    public function test_april_19_is_a_fixed_non_working_holiday(): void
    {
        $holidays = $this->holidaysBetween('2026-04-01', '2026-04-30');

        $this->assertArrayHasKey('2026-04-19', $holidays);
        $this->assertTrue($holidays['2026-04-19']['nonWorking']);
        $this->assertSame('Declaración de la Independencia', $holidays['2026-04-19']['title']);
        $this->assertArrayNotHasKey('decreed', $holidays['2026-04-19']);
    }

    public function test_decreed_holiday_inside_range_is_included(): void
    {
        DecreedHoliday::create(['date' => '2026-12-07', 'title' => 'Día no laborable por decreto']);

        $holidays = $this->holidaysBetween('2026-12-01', '2026-12-31');

        $this->assertSame([
            'title' => 'Día no laborable por decreto',
            'nonWorking' => true,
            'decreed' => true,
        ], $holidays['2026-12-07']);
    }

    public function test_decreed_holidays_on_range_boundaries_are_included(): void
    {
        DecreedHoliday::create(['date' => '2026-12-01', 'title' => 'Inicio']);
        DecreedHoliday::create(['date' => '2026-12-31', 'title' => 'Fin']);

        $holidays = $this->holidaysBetween('2026-12-01', '2026-12-31');

        $this->assertSame('Inicio', $holidays['2026-12-01']['title']);
        $this->assertSame('Fin', $holidays['2026-12-31']['title']);
        $this->assertTrue($holidays['2026-12-31']['decreed']);
    }

    public function test_decreed_holiday_outside_range_is_excluded(): void
    {
        DecreedHoliday::create(['date' => '2026-11-30', 'title' => 'Fuera de rango']);

        $holidays = $this->holidaysBetween('2026-12-01', '2026-12-31');

        $this->assertArrayNotHasKey('2026-11-30', $holidays);
    }

    public function test_decreed_holiday_overrides_fixed_holiday_on_same_date(): void
    {
        DecreedHoliday::create(['date' => '2026-12-24', 'title' => 'Decreto de Navidad']);

        $holidays = $this->holidaysBetween('2026-12-01', '2026-12-31');

        $this->assertSame('Decreto de Navidad', $holidays['2026-12-24']['title']);
        $this->assertTrue($holidays['2026-12-24']['decreed']);
    }

    private function holidaysBetween(string $start, string $end): array
    {
        return app(HolidayService::class)->getHolidaysInRange(Carbon::parse($start), Carbon::parse($end));
    }
}
