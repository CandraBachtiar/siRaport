@extends('layouts.guru-workspace')

@section('title', 'Riwayat Wali Kelas')

@section('content')
    <section class="mx-auto max-w-7xl">
        <p class="rk-eyebrow">Workspace baca historis</p>
        <h1 class="mt-2 text-3xl font-extrabold tracking-tight text-[#102d4b]">Riwayat Wali Kelas</h1>
        <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-600">Daftar ini hanya menampilkan penugasan yang tercatat untuk akun Anda. Akses ke siswa dan informasi akademik tetap diperiksa sesuai tanggal, periode, dan riwayat penempatannya.</p>

        <form method="GET" action="{{ route('guru.wali.riwayat.index') }}" class="mt-6 grid gap-4 rounded-2xl border border-slate-200 bg-white p-5 sm:grid-cols-2 lg:grid-cols-4">
            <div>
                <label for="tahun_ajaran_id" class="text-sm font-bold">Tahun ajaran</label>
                <select id="tahun_ajaran_id" name="tahun_ajaran_id" class="rk-field mt-2">
                    <option value="">Semua tahun ajaran</option>
                    @foreach ($periods as $periodOption)
                        <option value="{{ $periodOption->id }}" @selected($filters['tahun_ajaran_id'] === $periodOption->id)>{{ $periodOption->tahun }} · {{ $periodOption->semester }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="kelas_id" class="text-sm font-bold">Kelas</label>
                <select id="kelas_id" name="kelas_id" class="rk-field mt-2">
                    <option value="">Semua kelas</option>
                    @foreach ($classes as $classOption)
                        <option value="{{ $classOption->id }}" @selected($filters['kelas_id'] === $classOption->id)>{{ $classOption->tingkat }} {{ $classOption->nama }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="status" class="text-sm font-bold">Status</label>
                <select id="status" name="status" class="rk-field mt-2">
                    @foreach (['semua' => 'Semua status', 'aktif' => 'Aktif', 'historis' => 'Historis', 'mendatang' => 'Belum berlaku', 'tidak_terverifikasi' => 'Tidak dapat diverifikasi'] as $statusKey => $statusLabel)
                        <option value="{{ $statusKey }}" @selected($filters['status'] === $statusKey)>{{ $statusLabel }}</option>
                    @endforeach
                </select>
            </div>
            <div class="flex items-end gap-2">
                <button type="submit" class="rk-button rk-button-primary flex-1">Terapkan filter</button>
                <a href="{{ route('guru.wali.riwayat.index') }}" class="rk-button rk-button-secondary">Reset</a>
            </div>
        </form>

        <div class="mt-6 grid gap-4">
            @forelse ($rows as $row)
                @php($assignment = $row['assignment'])
                <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
                    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                        <div>
                            <span class="inline-flex rounded-full px-3 py-1 text-xs font-bold {{ ['aktif' => 'bg-emerald-50 text-emerald-700', 'historis' => 'bg-slate-100 text-slate-700', 'mendatang' => 'bg-blue-50 text-blue-700', 'tidak_terverifikasi' => 'bg-amber-50 text-amber-800'][$row['status']['key']] }}">{{ $row['status']['label'] }}</span>
                            <h2 class="mt-3 text-lg font-extrabold text-[#102d4b]">{{ $assignment->kelas?->tingkat }} {{ $assignment->kelas?->nama }}</h2>
                            <p class="mt-1 text-sm text-slate-600">{{ $assignment->tahunAjaran?->tahun ?? 'Periode tidak tersedia' }} · {{ $assignment->tahunAjaran?->semester ?? 'Semester tidak tersedia' }}</p>
                        </div>
                        <dl class="grid gap-x-8 gap-y-2 text-sm sm:grid-cols-2">
                            <div><dt class="text-slate-500">Mulai</dt><dd class="font-semibold text-slate-800">{{ $assignment->mulai_pada?->translatedFormat('j F Y') ?? 'Tidak tercatat' }}</dd></div>
                            <div><dt class="text-slate-500">Batas efektif</dt><dd class="font-semibold text-slate-800">{{ $row['effectiveEnd']?->locale('id')->translatedFormat('j F Y') ?? 'Tidak dapat dipastikan' }}</dd></div>
                        </dl>
                    </div>
                    <div class="mt-5 flex flex-wrap gap-3">
                        @if ($row['status']['key'] !== 'tidak_terverifikasi')
                            <a href="{{ route('guru.wali.riwayat.show', $assignment) }}" class="rk-button rk-button-primary">Buka konteks baca</a>
                        @else
                            <span class="rk-button cursor-not-allowed bg-slate-100 text-slate-500" aria-disabled="true">Akses perlu verifikasi data</span>
                        @endif
                        @if ($row['status']['key'] === 'aktif')
                            <a href="{{ route('guru.wali.dashboard', ['kelas_id' => $assignment->kelas_id, 'tahun_ajaran_id' => $assignment->tahun_ajaran_id]) }}" class="rk-button rk-button-secondary">Buka kelas aktif</a>
                        @endif
                    </div>
                </article>
            @empty
                <div class="rounded-2xl border border-dashed border-slate-300 bg-white p-8 text-center">
                    <h2 class="font-bold text-[#102d4b]">Belum ada riwayat yang sesuai</h2>
                    <p class="mt-2 text-sm text-slate-600">Periksa filter atau hubungi administrator untuk memastikan riwayat penugasan tercatat dengan benar.</p>
                </div>
            @endforelse
        </div>
    </section>
@endsection
