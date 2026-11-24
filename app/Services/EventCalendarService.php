<?php

/**
 * ---------------------------------------------------------------------------
 * MeruLink — Sistema de gestión hotelera
 * ---------------------------------------------------------------------------
 * Copyright (c) 2026 Hotel Plaza Meru. Todos los derechos reservados.
 *
 * Este software es propiedad exclusiva de Hotel Plaza Meru. Queda prohibida
 * su reproducción, distribución, comunicación pública, modificación o uso
 * total o parcial sin la autorización previa y por escrito del titular.
 * ---------------------------------------------------------------------------
 */

namespace App\Services;

use App\Http\Resources\EventResource;
use App\Models\Event;
use App\Support\EventDateRange;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class EventCalendarService
{
    public function __construct(
        protected BirthdayEventService $birthdayEventService,
        protected GoogleCalendarEventService $googleCalendarEventService
    ) {}

    public function getEvents(Request $request): Collection
    {
        $categoryKeysValue = $request->string('categoryKeys')->toString();
        $categoryKeys = array_values(array_filter(explode(',', $categoryKeysValue)));
        if (empty($categoryKeys) || in_array('all', $categoryKeys, true)) {
            $categoryKeys = ['all'];
        }

        $applyHistory = $request->boolean('history');
        $anyDateInCategory = $request->boolean('anyDateInCategory');
        $getAllCategories = in_array('all', $categoryKeys, true);
        $includeBirthdays = $getAllCategories || in_array('meru-birthdays', $categoryKeys, true);
        $includeGoogleEvents = in_array('google-calendar', $categoryKeys, true);
        $includeRegularEvents = $getAllCategories
            || count(array_diff($categoryKeys, ['meru-birthdays'])) > 0;

        $today = now();
        $year = $request->integer('year') ?: $today->year;
        $month = $request->filled('month') ? $request->integer('month') : null;
        $startOfYear = now()->setYear($year)->startOfYear();
        $endOfYear = now()->setYear($year)->endOfYear();
        $getAllYear = $getAllCategories || $anyDateInCategory;

        [$startDate, $endDate] = EventDateRange::resolve(
            $year,
            $month,
            $getAllYear,
            $applyHistory,
            $today
        );

        $events = collect();

        if ($includeRegularEvents) {
            $query = Event::with(['eventCategory', 'location'])->onlyEventOrigin();

            if (!$getAllCategories) {
                $query->whereHas('eventCategory', function ($query) use ($categoryKeys) {
                    $query->whereIn('key', $categoryKeys);
                });
            }

            if ($month || $getAllYear) {
                $query->whereBetween('start', [$startDate, $endDate]);
            } elseif ($applyHistory) {
                if ($year !== $today->year) {
                    $query->whereBetween('start', [$startOfYear, $endOfYear]);
                } else {
                    $query->whereBetween('start', [$startOfYear, $today]);
                }
            } else {
                $query->where('start', '>=', $startDate);
            }

            $query->orderBy('start', $applyHistory ? 'desc' : 'asc');

            $eventResults = EventResource::collection($query->get())->resolve();
            $events = $events->concat($eventResults);

            if ($includeGoogleEvents || $getAllCategories) {
                $googleEvents = $this->googleCalendarEventService
                    ->getFilteredEvents(
                        $year,
                        $startDate,
                        $endDate,
                        $applyHistory,
                        $today
                    );
                $events = $events->concat($googleEvents);
            }
        }

        if ($includeBirthdays) {
            $events = $events->concat(
                $this->birthdayEventService->calculateBirthdayEvents(
                    $startDate,
                    $endDate,
                    $year,
                    $applyHistory
                )
            );
        }

        if (in_array('ve-holidays', $categoryKeys, true)) {
            return $events
                ->sortBy(
                    fn ($event) => \Carbon\Carbon::parse($event['start'])->timestamp,
                    SORT_REGULAR,
                    $applyHistory
                )
                ->values();
        }

        return $events->values();
    }
}
