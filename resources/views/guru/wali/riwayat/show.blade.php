@extends('layouts.guru-workspace')

@section('title', 'Konteks Historis '.$class->nama)

@section('content')
    <section class="mx-auto max-w-6xl">
        <a href="{{ route('guru.wali.riwayat.index') }}" class="text-sm font-bold text-emerald-700">← Kembali ke Riwayat Wali Kelas</a>
        <div class="mt-4 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <p class="rk-eyebrow">Workspace historis</p>
                <h1 class="mt-2 text-3xl font-extrabold text-[#102d4b]">Kelas {{ $class->tingkat }} {{ $class->nama }}</h1>
                <p class="mt-2 text-sm text-slate-600">{{ $period->tahun }} · Semester {{ $period->semester }}</p>
            </div>
            <span class="inline-flex w-fit rounded-full bg-slate-100 px-3 py-1.5 text-xs font-bold text-slate-700">Baca saja · {{ $status['label'] }}</span>
        </div>

        <dl class="mt-6 grid gap-4 rounded-2xl border border-slate-200 bg-white p-5 text-sm sm:grid-cols-3">
            <div><dt class="text-slate-500">Masa penugasan mulai</dt><dd class="mt-1 font-bold">{{ $assignment->mulai_pada->locale('id')->translatedFormat('j F Y') }}</dd></div>
            <div><dt class="text-slate-500">Akhir penugasan</dt><dd class="mt-1 font-bold">{{ $assignment->berakhir_pada?->locale('id')->translatedFormat('j F Y') ?? $period->berakhir_pada?->locale('id')->translatedFormat('j F Y') ?? 'Tidak dapat dipastikan' }}</dd></div>
            <div><dt class="text-slate-500">Periode akademik</dt><dd class="mt-1 font-bold">{{ $period->mulai_pada?->locale('id')->translatedFormat('j F Y') ?? 'Tidak tercatat' }} – {{ $period->berakhir_pada?->locale('id')->translatedFormat('j F Y') ?? 'Tidak tercatat' }}</dd></div>
        </dl>

        @if ($accessUnavailable)
            <div class="mt-6 rounded-2xl border border-amber-200 bg-amber-50 p-5 text-sm leading-6 text-amber-900" role="status">
                Data penugasan atau batas periode belum cukup untuk membuktikan cakupan akses. Daftar siswa dan data akademik tidak ditampilkan. Hubungi administrator untuk memeriksa pencatatan riwayat.
            </div>
        @elseif ($assignment->mulai_pada->isFuture())
            <div class="mt-6 rounded-2xl border border-blue-200 bg-blue-50 p-5 text-sm leading-6 text-blue-900" role="status">
                Penugasan ini belum berlaku. Informasi siswa dan akademik baru tersedia setelah tanggal mulai penugasan.
            </div>
        @else
            <div class="mt-8">
                <h2 class="text-xl font-extrabold text-[#102d4b]">Siswa dalam cakupan penugasan</h2>
                <p class="mt-1 text-sm text-slate-600">Siswa hanya ditampilkan jika riwayat penempatannya beririsan dengan masa penugasan dan periode ini.</p>
                <div class="mt-4 grid gap-3">
                    @forelse ($students as $student)
                        <a href="{{ route('guru.wali.riwayat.student', [$assignment, $student]) }}" class="flex flex-col gap-2 rounded-xl border border-slate-200 bg-white p-4 transition hover:border-emerald-300 hover:bg-emerald-50/40 sm:flex-row sm:items-center sm:justify-between">
                            <span class="font-bold text-[#102d4b]">{{ $student->nama }}</span>
                            <span class="text-xs text-slate-500">NIS {{ $student->nis }} · Buka data bertanggal</span>
                        </a>
                    @empty
                        <div class="rounded-2xl border border-dashed border-slate-300 bg-white p-7 text-center text-sm text-slate-600">Tidak ada siswa dengan placement yang dapat diverifikasi dalam masa penugasan ini.</div>
                    @endforelse
                </div>
            </div>
        @endif
    </section>
@endsection
