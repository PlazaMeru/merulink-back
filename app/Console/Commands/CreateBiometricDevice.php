<?php

namespace App\Console\Commands;

use App\Models\BiometricDevice;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class CreateBiometricDevice extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'attendance:device-create
                            {name : Nombre descriptivo del dispositivo}
                            {--model= : Modelo del dispositivo}
                            {--serial= : Número de serie del dispositivo}
                            {--location= : Ubicación física del dispositivo}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Registra un dispositivo biométrico y genera su token de acceso a la API de asistencia.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $plainToken = Str::random(48);

        $device = BiometricDevice::create([
            'name' => $this->argument('name'),
            'model' => $this->option('model'),
            'serial_number' => $this->option('serial'),
            'location' => $this->option('location'),
            // Solo se guarda el hash; el token en texto plano se muestra una única vez
            'token_hash' => hash('sha256', $plainToken),
            'status' => true,
        ]);

        $this->info("Dispositivo #{$device->id} ({$device->name}) registrado correctamente.");
        $this->line("Token: {$plainToken}");
        $this->warn('Guarde este token ahora: no se volverá a mostrar.');

        return self::SUCCESS;
    }
}
