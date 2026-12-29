<?php

namespace App\Console\Commands;

use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\MedicalRecord;
use App\Models\Patient;
use App\Models\Plan;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\RecordTemplate;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PrepareShowcaseClinic extends Command
{
    public const SLUG = 'aura-clinic';

    protected $signature = 'clinic:prepare-showcase
                            {--password= : Owner password. Defaults to a local demo password}
                            {--fresh : Delete showcase clinical data and recreate it}';

    protected $description = 'Create or refresh Aura Clinic with realistic fictional data for the product demo video';

    public function handle(): int
    {
        $password = (string) ($this->option('password') ?: 'AuraDemo2026!');

        $clinic = DB::transaction(function () use ($password) {
            $clinic = $this->upsertClinic();
            $owner = $this->upsertUser($clinic, [
                'name' => 'Elena Vargas',
                'email' => 'elena.vargas@aura-clinic.example',
                'role' => User::ROLE_OWNER,
                'phone' => '+1 250 555 0148',
                'specialties' => ['Family Medicine'],
                'bio' => 'Family physician focused on preventive care and long-term follow-up.',
                'license_number' => 'CPSBC-44128',
            ], $password);
            $owner->syncRoles(['owner']);

            $doctor = $this->upsertUser($clinic, [
                'name' => 'Mateo Ruiz',
                'email' => 'mateo.ruiz@aura-clinic.example',
                'role' => User::ROLE_DOCTOR,
                'phone' => '+1 250 555 0192',
                'specialties' => ['Internal Medicine'],
                'bio' => 'Internist seeing adult patients for chronic and acute care.',
                'license_number' => 'CPSBC-44801',
            ], $password);
            $doctor->syncRoles(['doctor']);

            $reception = $this->upsertUser($clinic, [
                'name' => 'Lucia Herrera',
                'email' => 'lucia.herrera@aura-clinic.example',
                'role' => User::ROLE_RECEPTIONIST,
                'phone' => '+1 250 555 0177',
            ], $password);
            $reception->syncRoles(['receptionist']);

            $plan = Plan::findBySlug('clinica') ?? Plan::getFreePlan();
            $clinic->update([
                'owner_id' => $owner->id,
                'onboarding_completed_at' => now(),
                'is_manual_plan' => true,
                'manual_plan_reason' => 'Showcase clinic for the public demo video',
                'status' => 'active',
            ]);
            if ($plan) {
                $clinic->applyPlan($plan, activate: true);
            }

            return $clinic->fresh();
        });

        app()->instance('current_clinic', $clinic);

        $this->ensureClinicPresentation($clinic);

        if ($this->option('fresh') || ! Patient::where('clinic_id', $clinic->id)->where('medical_record_number', 'like', 'AC-%')->exists()) {
            $this->clearShowcaseData($clinic);
            $this->seedShowcaseData($clinic);
        }

        app()->forgetInstance('current_clinic');

        $this->info('Aura Clinic is ready.');
        $this->line('URL: /app/'.self::SLUG);
        $this->line('Public: /c/'.self::SLUG);
        $this->line('Owner: elena.vargas@aura-clinic.example');
        $this->line('Password: '.$password);

        return self::SUCCESS;
    }

    private function upsertClinic(): Clinic
    {
        $settings = array_merge(Clinic::getDefaultSettings(), [
            'billing_enabled' => true,
            'invoice_prefix' => 'AC-',
            'next_invoice_number' => 20,
            'tax_rate' => 5,
            'tax_label' => 'GST',
            'default_consultation_price' => 90,
            'send_reminders' => false,
            'allow_online_booking' => true,
            'require_booking_confirmation' => true,
            'description' => 'Family and internal medicine in Langford.',
        ]);

        $clinic = Clinic::withTrashed()->where('slug', self::SLUG)->first();
        $payload = [
            'name' => 'Aura Clinic',
            'slug' => self::SLUG,
            'email' => 'hello@aura-clinic.example',
            'phone' => '+1 250 555 0148',
            'address' => '728 Goldstream Ave',
            'city' => 'Langford',
            'country' => 'CA',
            'timezone' => 'America/Vancouver',
            'currency' => 'CAD',
            'locale' => 'en',
            'status' => 'active',
            'public_portal_enabled' => true,
            'public_portal_slug' => self::SLUG,
            'public_description' => 'Family and internal medicine with online booking, follow-up, and a clear record of every visit.',
            'public_show_doctors' => true,
            'public_seo_title' => 'Aura Clinic · Langford',
            'public_seo_description' => 'Book a visit at Aura Clinic in Langford.',
            'public_services' => [
                ['title' => 'Family medicine', 'description' => 'Annual exams, acute visits, and ongoing care.', 'icon' => 'check'],
                ['title' => 'Chronic care', 'description' => 'Blood pressure, diabetes, and medication follow-up.', 'icon' => 'check'],
                ['title' => 'Online booking', 'description' => 'Patients request a time from the clinic page.', 'icon' => 'check'],
            ],
            'settings' => $settings,
            'branding' => ['primary_color' => '#4f46e5', 'secondary_color' => '#10b981'],
        ];

        if ($clinic) {
            if ($clinic->trashed()) {
                $clinic->restore();
            }
            $clinic->update($payload);

            return $clinic->fresh();
        }

        return Clinic::create(array_merge($payload, Plan::registrationAttributesFrom(Plan::getFreePlan())));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function upsertUser(Clinic $clinic, array $attributes, string $password): User
    {
        $user = User::withTrashed()->where('email', $attributes['email'])->first();
        $payload = array_merge($attributes, [
            'clinic_id' => $clinic->id,
            'password' => $password,
            'locale' => 'en',
            'timezone' => 'America/Vancouver',
            'working_hours' => User::getDefaultWorkingHours(),
            'is_active' => true,
            'terms_accepted_at' => now(),
            'preferences' => [
                'tour_completed_at' => now()->toIso8601String(),
                'tour_skipped_at' => now()->toIso8601String(),
                'setup_checklist_dismissed' => true,
            ],
        ]);

        if ($user) {
            if ($user->trashed()) {
                $user->restore();
            }
            $user->update($payload);
            $user->forceFill(['email_verified_at' => now()])->save();

            return $user->fresh();
        }

        $user = User::create($payload);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user->fresh();
    }

    private function ensureClinicPresentation(Clinic $clinic): void
    {
        $path = 'clinics/'.$clinic->id.'/branding/aura-logo.png';
        if (! Storage::disk('public')->exists($path)) {
            Storage::disk('public')->put($path, $this->logoPng());
        }

        $branding = $clinic->branding ?? [];
        $branding['logo'] = $path;
        $branding['primary_color'] = '#4f46e5';
        $branding['secondary_color'] = '#10b981';
        $clinic->update(['branding' => $branding]);

        $this->ensureRecordTemplates($clinic);
    }

    private function ensureRecordTemplates(Clinic $clinic): void
    {
        foreach ($this->showcaseTemplates() as $template) {
            RecordTemplate::updateOrCreate(
                ['clinic_id' => $clinic->id, 'name' => $template['name']],
                array_merge($template, [
                    'created_by_user_id' => $clinic->owner_id,
                    'record_type' => 'consultation',
                ])
            );
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function showcaseTemplates(): array
    {
        return [
            [
                'name' => 'Consulta general',
                'specialty' => 'Medicina familiar',
                'chief_complaint' => 'Control de rutina o malestar reciente.',
                'present_illness' => 'Inicio, duración y síntomas asociados.',
                'physical_examination' => 'Signos vitales y exploración por aparatos.',
                'assessment' => 'Impresión clínica de la visita.',
                'plan' => 'Tratamiento, estudios y seguimiento.',
                'is_default' => true,
            ],
            [
                'name' => 'Control pediátrico',
                'specialty' => 'Pediatría',
                'chief_complaint' => 'Control de crecimiento o enfermedad aguda.',
                'present_illness' => 'Alimentación, sueño, vacunas y síntomas actuales.',
                'physical_examination' => 'Peso, talla, perímetro cefálico y exploración.',
                'assessment' => 'Desarrollo acorde a la edad o hallazgo actual.',
                'plan' => 'Indicaciones a la familia y próxima cita.',
                'is_default' => false,
            ],
            [
                'name' => 'Revisión dental',
                'specialty' => 'Odontología',
                'chief_complaint' => 'Dolor, sensibilidad o revisión periódica.',
                'present_illness' => 'Pieza afectada, tiempo de evolución y hábitos.',
                'physical_examination' => 'Odontograma, encías y oclusión.',
                'assessment' => 'Caries, inflamación o control sano.',
                'plan' => 'Limpieza, restauración o seguimiento.',
                'is_default' => false,
            ],
            [
                'name' => 'Control ginecológico',
                'specialty' => 'Ginecología',
                'chief_complaint' => 'Control anual o molestia ginecológica.',
                'present_illness' => 'Ciclo, anticoncepción y síntomas actuales.',
                'physical_examination' => 'Exploración según el motivo de consulta.',
                'assessment' => 'Hallazgos y necesidad de estudios.',
                'plan' => 'Tratamiento, citología o seguimiento.',
                'is_default' => false,
            ],
            [
                'name' => 'Consulta dermatológica',
                'specialty' => 'Dermatología',
                'chief_complaint' => 'Lesión, picor o cambio en la piel.',
                'present_illness' => 'Tiempo de evolución, extensión y tratamientos previos.',
                'physical_examination' => 'Descripción de la lesión y distribución.',
                'assessment' => 'Impresión dermatológica.',
                'plan' => 'Tratamiento tópico y control.',
                'is_default' => false,
            ],
            [
                'name' => 'Sesión de psicología',
                'specialty' => 'Psicología',
                'chief_complaint' => 'Motivo de consulta emocional o de seguimiento.',
                'present_illness' => 'Estado de ánimo, sueño y factores de estrés.',
                'physical_examination' => 'Observación del afecto y discurso.',
                'assessment' => 'Impresión clínica de la sesión.',
                'plan' => 'Tareas, frecuencia y próxima sesión.',
                'is_default' => false,
            ],
            [
                'name' => 'Control cardiológico',
                'specialty' => 'Cardiología',
                'chief_complaint' => 'Control de presión, dolor torácico o palpitaciones.',
                'present_illness' => 'Síntomas, adherencia y factores de riesgo.',
                'physical_examination' => 'Presión, frecuencia cardiaca y auscultación.',
                'assessment' => 'Control actual y riesgo cardiovascular.',
                'plan' => 'Ajuste de tratamiento y estudios.',
                'is_default' => false,
            ],
        ];
    }

    private function logoPng(): string
    {
        $image = imagecreatetruecolor(256, 256);
        $bg = imagecolorallocate($image, 79, 70, 229);
        $white = imagecolorallocate($image, 255, 255, 255);
        imagefilledrectangle($image, 0, 0, 256, 256, $bg);
        imagefilledellipse($image, 128, 128, 168, 168, $white);
        $inner = imagecolorallocate($image, 79, 70, 229);
        imagefilledellipse($image, 128, 128, 118, 118, $inner);
        imagestring($image, 5, 108, 118, 'AU', $white);
        ob_start();
        imagepng($image);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    private function clearShowcaseData(Clinic $clinic): void
    {
        $patientIds = Patient::where('clinic_id', $clinic->id)
            ->where('medical_record_number', 'like', 'AC-%')
            ->pluck('id');

        Prescription::where('clinic_id', $clinic->id)->where('folio', 'like', 'AC-RX-%')->forceDelete();
        Invoice::where('clinic_id', $clinic->id)->where('invoice_number', 'like', 'AC-%')->forceDelete();
        MedicalRecord::where('clinic_id', $clinic->id)->whereIn('patient_id', $patientIds)->forceDelete();
        Appointment::where('clinic_id', $clinic->id)->whereIn('patient_id', $patientIds)->forceDelete();
        Patient::where('clinic_id', $clinic->id)->whereIn('id', $patientIds)->forceDelete();
    }

    private function seedShowcaseData(Clinic $clinic): void
    {
        $owner = User::where('clinic_id', $clinic->id)->where('email', 'elena.vargas@aura-clinic.example')->firstOrFail();
        $doctor = User::where('clinic_id', $clinic->id)->where('email', 'mateo.ruiz@aura-clinic.example')->firstOrFail();
        $today = Carbon::now($clinic->timezone)->startOfDay();

        $people = [
            ['Sofia', 'Alvarez', 'female', '1988-04-12', 'A+', 'Seasonal allergies'],
            ['Daniel', 'Chen', 'male', '1976-09-03', 'O+', 'Hypertension'],
            ['Amelia', 'Brooks', 'female', '1994-01-27', 'B+', null],
            ['Noah', 'Patel', 'male', '1969-11-18', 'AB+', 'Type 2 diabetes'],
            ['Camila', 'Rossi', 'female', '2001-06-08', 'O-', null],
            ['Lucas', 'Nguyen', 'male', '1982-02-14', 'A-', 'Asthma'],
            ['Emma', 'Singh', 'female', '1990-08-21', 'B-', null],
            ['Owen', 'Fraser', 'male', '1958-12-02', 'O+', 'High cholesterol'],
            ['Valentina', 'Cruz', 'female', '1985-05-30', 'A+', null],
            ['Henry', 'Walsh', 'male', '1973-07-19', 'B+', 'Migraine'],
            ['Maya', 'Thompson', 'female', '1997-03-09', 'O+', null],
            ['Julian', 'Morales', 'male', '1964-10-25', 'AB-', 'Hypertension'],
        ];

        $patients = [];
        foreach ($people as $i => $person) {
            $patients[] = Patient::create([
                'clinic_id' => $clinic->id,
                'primary_doctor_id' => $i % 2 === 0 ? $owner->id : $doctor->id,
                'medical_record_number' => 'AC-'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT),
                'first_name' => $person[0],
                'last_name' => $person[1],
                'email' => strtolower($person[0].'.'.$person[1]).'@example.com',
                'phone' => '+1 250 555 '.str_pad((string) (2100 + $i), 4, '0', STR_PAD_LEFT),
                'gender' => $person[2],
                'birth_date' => $person[3],
                'blood_type' => $person[4],
                'allergies' => $person[5] === 'Seasonal allergies' ? 'Pollen' : null,
                'chronic_conditions' => $person[5],
                'city' => 'Langford',
                'state' => 'BC',
                'country' => 'CA',
                'is_active' => true,
                'last_visit_at' => now()->subDays($i + 1),
                'is_demo' => false,
            ]);
        }

        $todaySlots = [
            [0, $owner, '08:30', Appointment::STATUS_COMPLETED, 'Annual exam'],
            [1, $doctor, '09:00', Appointment::STATUS_COMPLETED, 'Blood pressure follow-up'],
            [2, $owner, '09:30', Appointment::STATUS_IN_PROGRESS, 'Sore throat'],
            [3, $doctor, '10:00', Appointment::STATUS_WAITING, 'Diabetes review'],
            [4, $owner, '10:30', Appointment::STATUS_CONFIRMED, 'Follow-up visit'],
            [5, $doctor, '11:00', Appointment::STATUS_CONFIRMED, 'Asthma check'],
            [6, $owner, '13:00', Appointment::STATUS_SCHEDULED, 'New patient consult'],
            [7, $doctor, '14:00', Appointment::STATUS_SCHEDULED, 'Lab results'],
            [8, $owner, '15:00', Appointment::STATUS_SCHEDULED, 'Medication review'],
        ];

        $appointments = [];
        foreach ($todaySlots as $slot) {
            $appointments[] = $this->makeAppointment($clinic, $patients[$slot[0]], $slot[1], $today, $slot[2], $slot[3], $slot[4]);
        }

        foreach ([1, 2, 3, 4, 7, 8] as $offset) {
            $day = $today->copy()->subDays($offset);
            if ($day->isWeekend()) {
                continue;
            }
            $patient = $patients[$offset % count($patients)];
            $appointments[] = $this->makeAppointment(
                $clinic,
                $patient,
                $offset % 2 === 0 ? $owner : $doctor,
                $day,
                '11:00',
                Appointment::STATUS_COMPLETED,
                'Follow-up visit'
            );
        }

        foreach ([1, 2, 3] as $offset) {
            $day = $today->copy()->addDays($offset);
            if ($day->isWeekend()) {
                $day->addDays(2);
            }
            $appointments[] = $this->makeAppointment(
                $clinic,
                $patients[$offset + 8],
                $owner,
                $day,
                '09:30',
                Appointment::STATUS_CONFIRMED,
                'Scheduled follow-up'
            );
        }

        $completed = array_values(array_filter($appointments, fn (Appointment $appointment) => $appointment->status === Appointment::STATUS_COMPLETED));
        $notes = [
            ['Annual exam', 'Patient reports good energy and regular exercise.', 'Continue current routine. Repeat labs in 12 months.'],
            ['Blood pressure follow-up', 'Home readings remain near target on current therapy.', 'Keep medication. Recheck in 8 weeks.'],
            ['Diabetes review', 'Fasting glucose improved since last visit.', 'Continue diet plan. Repeat A1c in 3 months.'],
            ['Migraine review', 'Two episodes this month, both relieved with current plan.', 'Keep rescue medication. Follow up if frequency rises.'],
        ];

        $records = [];
        foreach (array_slice($completed, 0, 4) as $idx => $appointment) {
            $note = $notes[$idx];
            $records[] = MedicalRecord::create([
                'clinic_id' => $clinic->id,
                'patient_id' => $appointment->patient_id,
                'doctor_id' => $appointment->doctor_id,
                'appointment_id' => $appointment->id,
                'record_type' => 'consultation',
                'title' => $note[0],
                'chief_complaint' => $note[0],
                'assessment' => $note[1],
                'plan' => $note[2],
                'vital_signs' => ['blood_pressure' => '122/78', 'heart_rate' => 72, 'temperature' => 36.6, 'weight' => 68],
                'status' => 'final',
                'finalized_at' => $appointment->appointment_date,
                'is_demo' => false,
            ]);
        }

        if ($records !== []) {
            $record = $records[1];
            $prescription = Prescription::create([
                'clinic_id' => $clinic->id,
                'patient_id' => $record->patient_id,
                'doctor_id' => $record->doctor_id,
                'medical_record_id' => $record->id,
                'status' => 'issued',
                'issued_at' => $record->finalized_at ?? now(),
                'valid_until' => Carbon::parse($record->finalized_at ?? now())->addDays(90),
                'diagnosis' => 'Hypertension',
                'notes' => 'Take in the morning with water.',
                'folio' => 'AC-RX-001',
                'is_demo' => false,
            ]);
            PrescriptionItem::create([
                'prescription_id' => $prescription->id,
                'medication_name' => 'Amlodipine 5 mg',
                'active_ingredient' => 'Amlodipine',
                'presentation' => 'Tablets',
                'dose' => '5 mg',
                'frequency' => 'Once daily',
                'duration' => '90 days',
                'instructions' => 'Take in the morning.',
                'quantity' => 90,
                'is_controlled' => false,
            ]);
        }

        foreach (array_slice($completed, 0, 4) as $idx => $appointment) {
            $paid = $idx !== 3;
            $invoice = Invoice::create([
                'clinic_id' => $clinic->id,
                'patient_id' => $appointment->patient_id,
                'doctor_id' => $appointment->doctor_id,
                'appointment_id' => $appointment->id,
                'created_by' => $owner->id,
                'invoice_number' => 'AC-'.str_pad((string) ($idx + 1), 6, '0', STR_PAD_LEFT),
                'issued_at' => $appointment->appointment_date,
                'due_at' => Carbon::parse($appointment->appointment_date)->addDays(14),
                'status' => $paid ? 'paid' : 'pending',
                'subtotal' => 90,
                'discount_amount' => 0,
                'tax_amount' => 4.50,
                'total' => 94.50,
                'paid_amount' => $paid ? 94.50 : 0,
                'currency' => 'CAD',
                'notes' => 'Office visit',
                'is_demo' => false,
            ]);
            InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'type' => InvoiceItem::TYPE_CONSULTATION,
                'description' => 'Office visit',
                'quantity' => 1,
                'unit_price' => 90,
                'discount_amount' => 0,
                'tax_rate' => 5,
                'total' => 94.50,
            ]);
        }
    }

    private function makeAppointment(
        Clinic $clinic,
        Patient $patient,
        User $doctor,
        Carbon $date,
        string $start,
        string $status,
        string $reason
    ): Appointment {
        $startAt = $date->copy()->setTimeFromTimeString($start);

        return Appointment::create([
            'clinic_id' => $clinic->id,
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'created_by' => $doctor->id,
            'appointment_type' => 'scheduled',
            'appointment_date' => $date->toDateString(),
            'start_time' => $startAt->format('H:i'),
            'end_time' => $startAt->copy()->addMinutes(30)->format('H:i'),
            'duration_minutes' => 30,
            'status' => $status,
            'reason' => $reason,
            'is_billable' => true,
            'consultation_price' => 90,
            'completed_at' => $status === Appointment::STATUS_COMPLETED ? $startAt : null,
            'created_via' => 'staff',
            'is_demo' => false,
        ]);
    }
}
