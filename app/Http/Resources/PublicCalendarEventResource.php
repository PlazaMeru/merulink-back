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

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PublicCalendarEventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $event = is_array($this->resource) ? $this->resource : [];
        $props = $event['extendedProps'] ?? [];
        $category = $props['category'] ?? null;
        $location = $props['location'] ?? null;

        if ($category instanceof JsonResource) {
            $category = $category->resolve($request);
        }

        if ($location instanceof JsonResource) {
            $location = $location->resolve($request);
        }

        return [
            'id' => $event['id'] ?? null,
            'title' => $event['title'] ?? '',
            'start' => $event['start'] ?? null,
            'end' => $event['end'] ?? null,
            'allDay' => (bool) ($event['allDay'] ?? false),
            'extendedProps' => [
                'category' => $category
                    ? [
                        'key' => $category['key'] ?? null,
                        'label' => $category['label'] ?? null,
                        'color' => $category['color'] ?? null,
                    ]
                    : null,
                'location' => $location
                    ? [
                        'area' => $location['area'] ?? null,
                    ]
                    : null,
                'description' => $props['description'] ?? '',
                'coloringDay' => (bool) (
                    $props['coloringDay']
                    ?? $props['coloring_day']
                    ?? false
                ),
            ],
        ];
    }
}
