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

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventTemplate;

use Illuminate\Http\Request;
use App\Http\Requests\StoreEventTemplateRequest;
use Illuminate\Support\Facades\DB;
use App\Http\Resources\EventTemplateResource;

class EventTemplateController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = EventTemplate::with(['event.eventCategory', 'event.location']);

        if ($request->filled('selectedCategory')) {
            $query->whereHas('event.eventCategory', function($q) use ($request) {
                $q->where('key', $request->selectedCategory);
            });
        }
        
        $templates = $query->get();

        return EventTemplateResource::collection($templates);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(EventTemplate $eventTemplate)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     *
     * La plantilla es un clon del evento original. 
     * En templates de eventos su categoría y sus fechas/horas no se editan.
     */
    public function update(StoreEventTemplateRequest $request, EventTemplate $eventTemplate)
    {
        $data = $request->validated();
        return DB::transaction(function () use ($eventTemplate, $data) {
            $eventTemplate->update(['name' => $data['name']]);

            $event = $eventTemplate->event;
            $props = $event->extended_props ?? [];

            foreach (['status', 'event_type', 'description', 'comments', 'create_alert', 'coloring_day'] as $key) {
                if (array_key_exists($key, $data['extended_props'] ?? [])) {
                    $props[$key] = $data['extended_props'][$key];
                }
            }

            // Limpiar restos de intentos previos de guardar horas en la plantilla
            unset($props['start_time'], $props['end_time']);

            $event->update([
                'title'          => $data['title'],
                'location_id'    => $data['location_id'] ?? null,
                'extended_props' => $props,
            ]);

            $eventTemplate->load(['event.eventCategory', 'event.location']);

            return new EventTemplateResource($eventTemplate);
        });
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(EventTemplate $eventTemplate)
    {
        return DB::transaction(function () use ($eventTemplate) {

            $eventId = $eventTemplate->event_id;

            Event::where('id', $eventId)->delete();
            $eventTemplate->delete();

            return response()->json([
                'message' => "La plantilla {$eventTemplate->title} ha sido eliminada correctamente."
            ], 200);
        });
    }
}
