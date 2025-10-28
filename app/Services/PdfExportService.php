<?php

namespace App\Services;

use App\Models\Agenda;
use App\Models\AgendaDetail;
use Barryvdh\DomPDF\Facade\Pdf as PDF;
use Illuminate\Http\Request;

class PdfExportService
{
    public function exportParticipantsPdf(Request $request)
    {
        // Optimasi memory dan waktu eksekusi untuk export PDF
        ini_set('memory_limit', '256M'); // Tingkatkan memory limit
        ini_set('max_execution_time', 120); // Tingkatkan timeout ke 120 detik

        $query = AgendaDetail::with(['agenda', 'masterDinas']);

        // Apply filters using trait - assuming Filterable trait is used in controller, but here we need to replicate or pass
        // For simplicity, assume filters are applied in controller, or move filter logic here
        // Since trait is used, perhaps pass the filtered query or apply here
        // To keep simple, assume request has filters, apply manually

        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->end_date);
        }
        if ($request->filled('agenda_id')) {
            $query->where('agenda_id', $request->agenda_id);
        }

        // Urutkan peserta berdasarkan jabatan prioritas: kepala dinas, sekretaris, kepala bidang, kepala seksi/kepala subbagian, lalu lainnya.
        $query = $query->orderByRaw("
            CASE
                WHEN LOWER(jabatan) LIKE '%kepala dinas%' THEN 0
                WHEN LOWER(jabatan) LIKE '%sekretaris dinas' OR LOWER(jabatan) LIKE '%sekretaris%' THEN 1
                WHEN LOWER(jabatan) LIKE '%kepala bidang, kabid%' THEN 2
                WHEN LOWER(jabatan) LIKE '%kepala seksi%' OR LOWER(jabatan) LIKE '%kepala subbagian%' THEN 3
                ELSE 4
            END
        ");

        // Hitung total record yang akan diexport
        $totalRecords = $query->count();

        // Jika lebih dari 50 record, chunking untuk performa
        if ($totalRecords > 50) {
            // Gunakan chunking: proses 25 record per chunk
            $participants = collect();
            $query->chunk(25, function ($chunk) use (&$participants) {
                $participants = $participants->merge($chunk);
                // Batasi maksimal 100 record total
                if ($participants->count() >= 100) {
                    return false; // Stop chunking
                }
            });
            // Ambil hanya 100 record pertama
            $participants = $participants->take(100);
        } else {
            // Jika kurang dari 50, ambil langsung
            $participants = $query->limit(100)->get();
        }

        // Get agenda filter if applied
        $agendaFilter = null;
        if ($request->filled('agenda_id')) {
            $agendaFilter = Agenda::with('masterDinas')->find($request->agenda_id);
        }

        // Siapkan logo kop surat (Pemkot.png) sebagai base64 agar aman untuk DomPDF
        $logoBase64 = null;
        try {
            $logoPathCandidates = [
                storage_path('app/public/Pemkot.png'), // lokasi yang Anda sebutkan
                public_path('Pemkot.png'),
                resource_path('Pemkot.png'),
                base_path('Pemkot.png'),
            ];
            foreach ($logoPathCandidates as $candidate) {
                if (file_exists($candidate)) {
                    $logoBase64 = 'data:image/png;base64,' . base64_encode(file_get_contents($candidate));
                    break;
                }
            }
        } catch (\Throwable $e) {
            // Abaikan jika logo tidak ditemukan; PDF tetap akan dibuat tanpa logo
            $logoBase64 = null;
        }

        // Konfigurasi DomPDF dengan opsi tambahan untuk optimasi performa
        $pdf = PDF::setOptions([
            'isHtml5ParserEnabled' => false, // Disable untuk performa lebih baik
            'isRemoteEnabled' => false, // Disable remote untuk keamanan dan performa
            'dpi' => 72, // DPI 72 untuk file lebih kecil
            'defaultFont' => 'sans-serif',
            'enable_php' => false,
            'chroot' => storage_path(), // Batas akses file hanya di storage path
            'enable_font_subsetting' => true, // Subset font untuk ukuran file lebih kecil
            'pdf_backend' => 'CPDF', // Gunakan CPDF backend yang lebih cepat
        ])->loadView('admin.participants.export-pdf', compact('participants', 'agendaFilter', 'logoBase64'));

        $filename = 'peserta_' . date('Y-m-d_H-i') . '.pdf';

        return $pdf->download($filename);
    }
}
