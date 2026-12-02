@extends('layouts.guru-workspace')

@section('title', 'Riwayat Akademik '.$student->nama)

@section('content')
    <section class="mx-auto max-w-6xl">
        <a href="{{ route('guru.wali.riwayat.show', $assignment) }}" class="text-sm font-bold text-emerald-700">← Kembali ke konteks kelas</a>
        <div class="mt-4 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <p class="rk-eyebrow">Data akademik historis · baca saja</p>
                <h1 class="mt-2 text-3xl font-extrabold text-[#102d4b]">{{ $student->nama }}</h1>
                <p class="mt-2 text-sm text-slate-600">NIS {{ $student->nis }} · Kelas {{ $class->tingkat }} {{ $class->nama }} · {{ $period->tahun }} · {{ $period->semester }}</p>
            </div>
            @if ($canPreview)
                <a href="{{ route('guru.wali.riwayat.preview', [$assignment, $student]) }}" class="rk-button rk-button-secondary">Preview rapor rekonstruksi</a>
            @endif
        </div>

        <div class="mt-6 rounded-2xl border border-blue-200 bg-blue-50 p-5 text-sm leading-6 text-blue-900">
            Informasi di bawah dibatasi pada penilaian yang tanggal tersimpannya berada dalam masa tugas dan placement siswa yang terverifikasi. Halaman ini tidak menyediakan pengubahan, validasi, keputusan kenaikan kelas, atau pencetakan.
        </div>

        <section class="mt-8">
            <h2 class="text-xl font-extrabold text-[#102d4b]">Penilaian dalam cakupan tanggal</h2>
            <div class="mt-4 overflow-hidden rounded-2xl border border-slate-200 bg-white">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
                        <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500"><tr><th class="px-5 py-3">Tanggal</th><th class="px-5 py-3">Mata pelajaran</th><th class="px-5 py-3">Penilaian</th><th class="px-5 py-3">Nilai</th><th class="px-5 py-3">Deskripsi tersimpan</th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            @php($rows = $assessments->flatMap(fn ($assessment) => $assessment->nilai->map(fn ($score) => ['assessment' => $assessment, 'score' => $score])))
                            @forelse ($rows as $row)
                                <tr class="align-top"><td class="whitespace-nowrap px-5 py-4">{{ $row['assessment']->tanggal->locale('id')->translatedFormat('j F Y') }}</td><td class="px-5 py-4">{{ $row['assessment']->pengampu?->mataPelajaran?->nama ?? 'Mata pelajaran tidak tersedia' }}</td><td class="px-5 py-4">{{ $row['assessment']->nama }}</td><td class="px-5 py-4 font-bold">{{ $row['score']->nilai ?? 'Belum diisi' }}</td><td class="px-5 py-4">{{ $row['score']->deskripsi?->deskripsi_akhir ?? 'Belum tersedia' }}</td></tr>
                            @empty
                                <tr><td colspan="5" class="px-5 py-10 text-center text-slate-500">Tidak ada rekaman penilaian yang dapat ditampilkan pada cakupan ini.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
    </section>
@endsection
