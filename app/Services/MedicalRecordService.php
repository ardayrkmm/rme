<?php

namespace App\Services;

use App\Interfaces\MedicalRecordServiceInterface;
use App\Interfaces\MedicalRecordRepositoryInterface;
use App\Models\Appointment;
use App\Models\Payment;
use App\Models\PaymentDetail;
use App\Models\ServiceMaster;
use App\Models\TherapySession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Barryvdh\DomPDF\Facade\Pdf;
use Exception;

class MedicalRecordService implements MedicalRecordServiceInterface
{
    protected $medicalRecordRepository;

    public function __construct(MedicalRecordRepositoryInterface $medicalRecordRepository)
    {
        $this->medicalRecordRepository = $medicalRecordRepository;
    }

    public function getPaginatedRecords(array $filters = [], int $perPage = 15)
    {
        return $this->medicalRecordRepository->getPaginated($filters, $perPage);
    }

    public function getPatientHistory(string $patientId, array $filters = [], int $perPage = 15)
    {
        return $this->medicalRecordRepository->getByPatientId($patientId, $filters, $perPage);
    }

    public function getMedicalRecordById(string $id)
    {
        $record = $this->medicalRecordRepository->findByIdWithTrashed($id, ['patient', 'physiotherapist', 'appointment', 'service']);

        if (!$record) {
            throw new Exception('Rekam medis tidak ditemukan', 404);
        }

        return $record;
    }

    public function createRecord(array $data)
    {
        if (empty($data['visit_number'])) {
            $data['visit_number'] = $this->generateVisitNumber();
        }

        if (isset($data['attachment'])) {
            $data['attachment'] = $data['attachment']->store('medical_records/attachments', 'public');
        }

        return DB::transaction(function () use ($data) {
            $record = $this->medicalRecordRepository->create($data);
            $this->finalizeAppointmentAndGeneratePayment($record, $data);

            return $record;
        });
    }

    /**
     * Selesaikan janji temu terkait, sinkronkan sesi terapi, dan terbitkan tagihan pending otomatis.
     */
    protected function finalizeAppointmentAndGeneratePayment($record, array $data): void
    {
        $appointment = null;

        if (! empty($record->appointment_id)) {
            $appointment = Appointment::with('serviceMaster')->find($record->appointment_id);
        } elseif (! empty($record->patient_id) && ! empty($record->physiotherapist_id)) {
            // Jika dibuat dari menu Rekam Medis tanpa memilih appointment, kaitkan bila ada 1 janji aktif yang sudah tiba hari ini
            $appointment = Appointment::with('serviceMaster')
                ->where('patient_id', $record->patient_id)
                ->where('physiotherapist_id', $record->physiotherapist_id)
                ->where('status', 'telah_tiba')
                ->orderBy('appointment_date')
                ->first();

            if ($appointment) {
                $record->update(['appointment_id' => $appointment->id]);
            }
        }

        if (! $appointment) {
            return;
        }

        // Pastikan record therapy_sessions tercatat untuk integritas relasi & privasi histori fisioterapis
        $session = TherapySession::where('appointment_id', $appointment->id)->first();
        if (! $session) {
            $session = TherapySession::create([
                'patient_id' => $record->patient_id,
                'physiotherapist_id' => $record->physiotherapist_id,
                'appointment_id' => $appointment->id,
                'service_master_id' => $record->service_id ?? $appointment->service_master_id,
                'therapy_date' => $record->examination_date ? $record->examination_date->toDateString() : now()->toDateString(),
                'complaint' => $data['anamnesis'] ?? ($appointment->complaint ?? '-'),
                'treatment_given' => $data['therapy'] ?? '-',
                'status' => 'completed',
            ]);
        } elseif ($session->status !== 'completed') {
            $session->update(['status' => 'completed']);
        }

        if (! in_array($appointment->status, ['completed', 'cancelled'], true)) {
            $appointment->update(['status' => 'completed']);
        }

        // Buat tagihan pending otomatis bila appointment/sesi ini belum memiliki tagihan
        $hasPayment = Payment::where('appointment_id', $appointment->id)
            ->orWhere('therapy_session_id', $session->id)
            ->exists();

        if ($hasPayment) {
            return;
        }

        $service = ServiceMaster::find($record->service_id ?? $appointment->service_master_id);
        if (! $service) {
            return;
        }

        $price = (float) ($service->base_price ?? $service->getAttribute('price') ?? 0);
        $dateCode = date('Ymd');
        $seq = Payment::whereDate('created_at', date('Y-m-d'))->count() + 1;
        $invoiceNumber = "INV-{$dateCode}-".str_pad((string) $seq, 4, '0', STR_PAD_LEFT);

        $payment = Payment::create([
            'invoice_number' => $invoiceNumber,
            'appointment_id' => $appointment->id,
            'therapy_session_id' => $session->id,
            'patient_id' => $record->patient_id,
            'physiotherapist_id' => $record->physiotherapist_id,
            'payment_date' => now(),
            'payment_method' => 'Tunai',
            'status' => 'Pending',
            'subtotal' => $price,
            'discount' => 0,
            'tax' => 0,
            'total' => $price,
            'notes' => 'Tagihan otomatis setelah pengisian Rekam Medis',
        ]);

        PaymentDetail::create([
            'payment_id' => $payment->id,
            'service_master_id' => $service->id,
            'quantity' => 1,
            'price' => $price,
            'subtotal' => $price,
        ]);
    }

    public function updateRecord(string $id, array $data)
    {
        $record = $this->medicalRecordRepository->find($id);

        if (!$record) {
            throw new Exception('Rekam medis tidak ditemukan', 404);
        }

        if (isset($data['attachment'])) {
            if ($record->attachment) {
                Storage::disk('public')->delete($record->attachment);
            }
            $data['attachment'] = $data['attachment']->store('medical_records/attachments', 'public');
        }

        return $this->medicalRecordRepository->update($id, $data);
    }

    protected function generateVisitNumber(): string
    {
        $today = \Carbon\Carbon::today();
        $datePrefix = 'VN-' . $today->format('Ymd') . '-';

        $latestRecord = $this->medicalRecordRepository->getLatestRecordToday();

        if ($latestRecord && strpos($latestRecord->visit_number, $datePrefix) === 0) {
            $lastSequence = (int) substr($latestRecord->visit_number, -4);
            $newSequence = $lastSequence + 1;
        } else {
            $newSequence = 1;
        }

        return $datePrefix . str_pad((string) $newSequence, 4, '0', STR_PAD_LEFT);
    }

    public function deleteRecord(string $id)
    {
        return $this->medicalRecordRepository->delete($id);
    }

    public function exportPdf(string $id)
    {
        $record = $this->medicalRecordRepository->find($id);

        if (!$record) {
            throw new Exception('Rekam medis tidak ditemukan', 404);
        }

        $record->load(['patient', 'physiotherapist', 'appointment', 'service']);

        // Mengasumsikan package barryvdh/laravel-dompdf terinstall
        // dan file view resources/views/pdf/medical_record.blade.php tersedia
        $pdf = Pdf::loadView('pdf.medical_record', compact('record'));
        
        return $pdf;
    }
}
