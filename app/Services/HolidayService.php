<?php

namespace App\Services;

use Carbon\Carbon;

class HolidayService
{
    protected GoogleCalendarService $googleCalendarService;
    protected NationalHolidayService $nationalHolidayService;

    /**
     * Fuente única de feriados fijos: config/holidays.php
     */
    protected function fixedHolidays(): array
    {
        return config('holidays.fixed', []);
    }

    public function __construct(
        GoogleCalendarService $googleCalendarService,
        NationalHolidayService $nationalHolidayService,
    ) {
        $this->googleCalendarService = $googleCalendarService;
        $this->nationalHolidayService = $nationalHolidayService;
    }

    /**
     * Obtiene todos los días feriados (fijos + rotativos) en el rango de fechas
     * Retorna: ['YYYY-MM-DD' => ['title' => 'Nombre', 'nonWorking' => true]]
     */
    public function getHolidaysInRange(Carbon $start, Carbon $end): array
    {
        $holidayMap = [];
        $years = array_unique([$start->year, $end->year]);

        foreach ($years as $year) {
            // Mapear Feriados Fijos
            foreach ($this->fixedHolidays() as $monthDay => $title) {
                $dateKey = "{$year}-{$monthDay}";
                $holidayMap[$dateKey] = [
                    'title' => $title,
                    'nonWorking' => true
                ];
            }

            // Mapear Feriados Rotativos desde Google Calendar
            $googleEvents = $this->googleCalendarService->fetchHolidays($year);
            if (!empty($googleEvents)) {
                foreach ($googleEvents as $event) {
                    if ($this->nationalHolidayService->isRotativeByTitle($event['title'] ?? '')) {
                        $dateKey = substr($event['start'], 0, 10); // Extrae YYYY-MM-DD
                        $holidayMap[$dateKey] = [
                            'title' => $event['title'] ?? 'Feriado Rotativo',
                            'nonWorking' => true
                        ];
                    }
                }
            }
        }

        // El config y Google traen los feriados de todo el año: se devuelven solo
        // los que caen dentro del rango pedido.
        $startDate = $start->format('Y-m-d');
        $endDate   = $end->format('Y-m-d');

        return array_filter(
            $holidayMap,
            fn ($holiday, $date) => $date >= $startDate && $date <= $endDate,
            ARRAY_FILTER_USE_BOTH
        );
    }
}