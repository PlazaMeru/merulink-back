<?php

namespace App\Services;

use App\Models\Event;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class EventToScheduleService
{
    /**
     * Obtiene y mapea los eventos con resaltado activo dentro de un rango quincenal/mensual.
     *
     * @param string $start Fecha de inicio (YYYY-MM-DD)
     * @param string $end Fecha de fin (YYYY-MM-DD)
     * @return Collection
     */
    public function getHighlightedEventsForPeriod(string $start, string $end): Collection
    {
        return Event::query()
            ->with([
                'eventCategory:id,key,label',
                'location:id,area,floor,reference_point',
            ])
            ->where(function ($q) use ($start, $end) {
                // Compara limpiamente Año-Mes-Día ignorando horas
                $q->whereDate('start', '>=', $start)->whereDate('start', '<=', $end)
                  ->orWhereDate('end', '>=', $start)->whereDate('end', '<=', $end)
                  ->orWhere(function ($deep) use ($start, $end) {
                      $deep->whereDate('start', '<=', $start)
                           ->whereDate('end', '>=', $end);
                  });
            })
            ->where('extended_props->coloring_day', true)
            ->get(['id', 'title', 'start', 'end', 'all_day', 'event_category_id', 'location_id', 'extended_props'])
            ->map(function ($event) {
                $props = $event->extended_props ?? [];

                return [
                    'id'           => $event->id,
                    'title'        => $event->title,
                    // Formato sin zona horaria, para que el front lo lea como local
                    'start'        => $event->start ? Carbon::parse($event->start)->format('Y-m-d H:i:s') : null,
                    'end'          => $event->end ? Carbon::parse($event->end)->format('Y-m-d H:i:s') : null,
                    'all_day'      => (bool) $event->all_day,
                    'coloring_day' => $props['coloring_day'] ?? true,
                    // Datos para el detalle: pueden venir vacios en feriados
                    // nacionales o eventos de Google, el front los omite.
                    'category'     => $event->eventCategory?->label,
                    'location'     => $event->location?->area,
                    'status'       => $props['status'] ?? null,
                    'event_type'   => $props['event_type'] ?? null,
                    'description'  => $props['description'] ?? null,
                    'comments'     => $props['comments'] ?? null,
                ];
            });
    }
}