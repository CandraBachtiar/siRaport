@extends('layouts.guru-workspace')

@section('title', 'Preview Rapor Rekonstruksi '.$student->nama)

@section('content')
    <section class="mx-auto max-w-5xl">
        <a href="{{ route('guru.wali.riwayat.student', [$assignment, $student]) }}" class="text-sm font-bold text-emerald-700">← Kembali ke data akademik historis</a>
        <p class="rk-eyebrow mt-5">Preview historis · baca saja</p>
        <h1 class="mt-2 text-3xl font-extrabold text-[#102d4b]">Rapor Rekonstruksi: {{ $student->nama }}</h1>
        <p class="mt-2 text-sm text-slate-600">Kelas {{ $class->tingkat }} {{ $class->nama }} · {{ $period->tahun }} · Semester {{ $period->semester }}</p>
        <div class="mt-6 rounded-2xl border border-amber-200 bg-amber-50 p-5 text-sm leading-6 text-amber-900">
            Preview ini merupakan rekonstruksi dari data yang tersimpan dan dapat berubah jika data sumber dikoreksi. Tampilan ini bukan snapshot arsip rapor final dan tidak menyediakan fitur cetak.
        </div>

        <article class="mt-6 grid gap-6 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <section>
                <h2 class="text-lg font-extrabold text-[#102d4b]">Penilaian bertanggal</h2>
                <ul class="mt-3 divide-y divide-slate-100">
                    @forelse ($assessments as $assessment)
                        @foreach ($assessment->nilai as $score)
                            <li class="grid gap-1 py-3 sm:grid-cols-[10rem_1fr_auto]"><span class="text-sm text-slate-500">{{ $assessment->tanggal->locale('id')->translatedFormat('j F Y') }}</span><span class="text-sm">{{ $assessment->pengampu?->mataPelajaran?->nama }} · {{ $assessment->nama }}</span><strong class="text-sm">{{ $score->nilai ?? 'Belum diisi' }}</strong></li>
                        @endforeach
                    @empty
                        <li class="py-4 text-sm text-slate-500">Tidak ada rekaman penilaian yang tersedia.</li>
                    @endforelse
                </ul>
            </section>

            <section class="border-t border-slate-200 pt-5">
                <h2 class="text-lg font-extrabold text-[#102d4b]">Data rapor tersimpan</h2>
                <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-3">
                    @foreach (['sakit' => 'Sakit', 'izin' => 'Izin', 'tanpa_keterangan' => 'Tanpa keterangan'] as $field => $label)
                        <div class="rounded-xl bg-slate-50 p-4"><dt class="text-slate-500">{{ $label }}</dt><dd class="mt-1 font-bold">{{ $record?->$field ?? 'Belum diisi' }}</dd></div>
                    @endforeach
                </dl>
                <div class="mt-4"><h3 class="text-sm font-bold">Catatan wali kelas</h3><p class="mt-2 whitespace-pre-line text-sm leading-6 text-slate-700">{{ $record?->catatan_wali_kelas ?: 'Belum diisi' }}</p></div>
                <div class="mt-4"><h3 class="text-sm font-bold">Kokurikuler</h3><p class="mt-2 whitespace-pre-line text-sm leading-6 text-slate-700">{{ $record?->kokurikuler ?: 'Belum diisi' }}</p></div>
                <div class="mt-4"><h3 class="text-sm font-bold">Ekstrakurikuler</h3>
                    @forelse ($activities as $activity)
                        <p class="mt-2 text-sm text-slate-700">{{ $activity->nama_kegiatan }}{{ $activity->keterangan ? ' · '.$activity->keterangan : '' }}</p>
                    @empty
                        <p class="mt-2 text-sm text-slate-500">Belum tersedia.</p>
                    @endforelse
                </div>
            </section>
        </article>
    </section>
@endsection
