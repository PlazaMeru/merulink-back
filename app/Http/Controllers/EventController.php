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
use App\Models\EventCategory;
use App\Models\EventContact;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\EventTemplateService;
use App\Services\EventContactService;

use App\Http\Resources\EventResource;
use App\Http\Requests\StoreEventRequest;
use App\Http\Requests\BatchBankingEventRequest;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use App\Helpers\ApiResponseHelper;
use App\Http\Resources\PublicCalendarEventResource;
use App\Services\EventCalendarService;

class EventController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    
    // use Illuminate\Support\Facades\DB;

    public function index(Request $request, EventCalendarService $calendarService)
    {
        $events = $calendarService->getEvents($request);

        return response()->json(['data' => $events->all()]);
    }

    public function publicIndex(Request $request, EventCalendarService $calendarService)
    {
        $events = $calendarService->getEvents($request);

        return ApiResponseHelper::createResponse(
            'ok',
            'public_calendar_events_fetched',
            'Eventos públicos obtenidos correctamente',
            PublicCalendarEventResource::collection($events)->resolve()
        );
    }


    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreEventRequest $request, EventTemplateService $templateService, EventContactService $eventContactService)
    {
        $data = $request->validated();
        return DB::transaction(function () use ($data, $templateService, $eventContactService) {

            $data['event_category_id'] = EventCategory::where('key', $data['category_key'])->value('id');
            // return response()->json([ 'data' => $data ]);
            $event = Event::create($data);

            if (filled($data['template_name']) && !$event->templateOrigin()->exists()) {
                $templateService->createFromEvent($event, $data['template_name']);
            }

            if(filled($data['contacts'])) {
                $eventContactService->syncContacts($event, $data['contacts']);
            }


            return new EventResource($event->load([
                'eventCategory',
                // 'templateOrigin', 
                'location',
                'contacts.phones'
            ]));
        });

    }

    /**
     * Display the specified resource.
     */
    public function show(Event $event)
    {
        return new EventResource($event->load([
            'parent',
            'eventCategory', 
            'location', 
            'templateOrigin',
            'contacts.phones'
        ]));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(StoreEventRequest $request, Event $event, EventTemplateService $templateService, EventContactService $eventContactService)
    {
        $data = $request->validated();
        return DB::transaction(function () use ($data, $event, $templateService, $eventContactService) {

            $data['event_category_id'] = EventCategory::where('key', $data['category_key'])->value('id');

            $event->update($data);

            // Verifica si parentEvent trajo datos y actualizar el parentEvent
            if (!empty($data['parentEvent']) && isset($data['parentEvent']['id'])) {
                
                $parentEvent = Event::find($data['parentEvent']['id']);

                if ($parentEvent) {
                    $parentEvent->update([
                        'repeat_event'    => $data['parentEvent']['repeat_event'],
                        'repeat_interval' => $data['parentEvent']['repeat_interval'],
                        'repeat_until'    => $data['parentEvent']['repeat_until'],
                        'repeat_always'    => $data['parentEvent']['repeat_always'],
                        'is_repeat_active' => $data['parentEvent']['is_repeat_active']
                    ]);
                }
            }

            if (filled($data['template_name']) && !$event->templateOrigin()->exists()) {
                $templateService->createFromEvent($event, $data['template_name']);
            }

            if(filled($data['contacts'])) {
                $eventContactService->syncContacts($event, $data['contacts']);
            }

            return new EventResource($event->load([
                'eventCategory',
                'location',
                'templateOrigin',
                'contacts.phones'
            ]));
        });

    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Event $event)
    {
        if ($event->status->isConfirmed()) {
            return response()->json([
                'message' => 'No se puede eliminar un evento que está confirmado.'
            ], 422);
        }

        $event->delete();

        return response()->json([
            'message' => "El evento {$event->title} ha sido eliminado correctamente."
        ], 200);
    }

    public function batchBanking(BatchBankingEventRequest $request) 
    {   
        $data = $request->validated(); // { year, category_key, events: [...] }
        $year = (int) $data['year'];
        $events = $data['events'] ?? [];

        return DB::transaction(function () use ($data, $year, $events) {
            
            // En este caso los eventos siempre tienen la misma categoría
            $eventCategoryId = EventCategory::where('key', $data['category_key'])->value('id');

            // Solo se reemplazan las fechas del año solicitado (los demás años se conservan)
            if ($eventCategoryId) {
                Event::where('event_category_id', $eventCategoryId)
                    ->whereYear('start', $year)
                    ->delete();
            }

            $createdEvents = new EloquentCollection;
            foreach ($events as $eventData) {
                $eventData['event_category_id'] = $eventCategoryId;
                $event = Event::create($eventData);
                $createdEvents->push($event);
            }

            return EventResource::collection($createdEvents->load(['eventCategory']));
        });
    }
}