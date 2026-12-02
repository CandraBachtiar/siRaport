@extends('layouts.admin-v2')

@section('title', 'Edit Kelas')

@section('content')
    <section class="mx-auto max-w-3xl">
        <a href="{{ route('admin.kelas.index') }}" class="inline-flex items-center gap-2 text-sm font-semibold text-slate-500 transition hover:text-emerald-700">&larr; Kembali ke Data Kelas</a>
        <div class="mt-6 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm shadow-slate-900/[0.03] sm:p-8">
            <div class="border-b border-slate-200 pb-6">
                <p class="text-sm font-semibold text-emerald-600">Data Kelas</p>
                <h1 class="mt-2 text-2xl font-extrabold tracking-tight text-[#102d4b]">Edit Kelas</h1>
                <p class="mt-2 text-sm leading-6 text-slate-500">Perbarui identitas kelas. Penugasan wali kelas dikelola melalui riwayat agar setiap perubahan memiliki bukti audit.</p>
            </div>

            <div class="pt-6">
                @include('admin.kelas._form', [
                    'action' => route('admin.kelas.update', $kelas),
                    'method' => 'PUT',
                    'kelas' => $kelas,
                    'submitLabel' => 'Simpan Perubahan',
                ])
            </div>
        </div>
    </section>

    @if ($kelas->wali_kelas_id !== null && $riwayatWaliKelas->isEmpty())
        <section class="mx-auto mt-6 max-w-5xl rounded-2xl border border-amber-200 bg-amber-50 p-5 text-sm leading-6 text-amber-900" role="status">
            <h2 class="font-bold">Penugasan legacy belum memiliki riwayat</h2>
            <p class="mt-1">Wali kelas yang tercatat saat ini, {{ $kelas->waliKelas?->nama ?? 'tidak tersedia' }}, dipertahankan tanpa mengarang tanggal penugasan. Catat riwayat berdasarkan tanggal dan bukti resmi yang telah diverifikasi.</p>
        </section>
    @endif

    <section class="mx-auto mt-8 grid max-w-5xl gap-6 lg:grid-cols-2">
        <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <h2 class="text-lg font-extrabold text-[#102d4b]">Catat Wali Kelas</h2>
            <p class="mt-2 text-sm leading-6 text-slate-500">Penugasan disimpan sebagai riwayat. Jika tanggalnya berurutan, penugasan sebelumnya akan ditutup sehari sebelum tanggal mulai baru.</p>
            <form method="POST" action="{{ route('admin.kelas.riwayat-wali-kelas.store', $kelas) }}" class="mt-5 grid gap-4">
                @csrf
                <label class="grid gap-2 text-sm font-semibold text-slate-700">Guru
                    <select name="guru_id" required class="h-11 rounded-xl border border-slate-300 bg-white px-3">
                        @foreach ($guruList as $guru)
                            <option value="{{ $guru->id }}">{{ $guru->nama }}{{ $guru->nip ? ' — '.$guru->nip : '' }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="grid gap-2 text-sm font-semibold text-slate-700">Tahun ajaran
                    <select name="tahun_ajaran_id" required class="h-11 rounded-xl border border-slate-300 bg-white px-3">
                        @foreach ($tahunAjaranList as $tahun)
                            <option value="{{ $tahun->id }}">{{ $tahun->tahun }} · {{ $tahun->semester }}{{ $tahun->aktif ? ' (aktif)' : '' }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="grid gap-2 text-sm font-semibold text-slate-700">Tanggal mulai
                    <input name="mulai_pada" type="date" required class="h-11 rounded-xl border border-slate-300 px-3">
                </label>
                <label class="grid gap-2 text-sm font-semibold text-slate-700">Alasan
                    <textarea name="alasan" required minlength="3" maxlength="2000" rows="2" class="rounded-xl border border-slate-300 p-3"></textarea>
                </label>
                <label class="grid gap-2 text-sm font-semibold text-slate-700">Referensi bukti
                    <input name="referensi_bukti" required minlength="3" maxlength="1000" class="h-11 rounded-xl border border-slate-300 px-3">
                </label>
                <button type="submit" class="h-11 rounded-xl bg-emerald-600 px-5 text-sm font-bold text-white hover:bg-emerald-700">Catat Penugasan</button>
            </form>
        </div>

        <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <h2 class="text-lg font-extrabold text-[#102d4b]">Riwayat Penugasan</h2>
            <div class="mt-4 grid gap-4">
                @forelse ($riwayatWaliKelas as $riwayat)
                    <article class="rounded-xl border border-slate-200 p-4">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <p class="font-bold text-slate-800">{{ $riwayat->guru->nama }}</p>
                                <p class="mt-1 text-sm text-slate-500">{{ $riwayat->tahunAjaran->tahun }} · {{ $riwayat->tahunAjaran->semester }}</p>
                                <p class="mt-1 text-sm text-slate-600">{{ $riwayat->mulai_pada->format('d M Y') }} – {{ $riwayat->berakhir_pada?->format('d M Y') ?? 'berjalan' }}</p>
                            </div>
                            <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-bold text-slate-600">{{ $riwayat->audit->count() }} audit</span>
                        </div>
                        <p class="mt-2 text-sm text-slate-600">{{ $riwayat->alasan }}</p>
                        <details class="mt-3 text-sm">
                            <summary class="cursor-pointer font-semibold text-amber-700">Koreksi penugasan</summary>
                            <form method="POST" action="{{ route('admin.kelas.riwayat-wali-kelas.correct', [$kelas, $riwayat]) }}" class="mt-3 grid gap-3 border-t border-slate-100 pt-4">
                                @csrf
                                @method('PUT')
                                <label class="grid gap-1 text-xs font-bold text-slate-600">Guru
                                    <select name="guru_id" required class="h-10 rounded-lg border border-slate-300 bg-white px-3 text-sm">
                                        @foreach ($guruList as $guru)
                                            <option value="{{ $guru->id }}" @selected($riwayat->guru_id === $guru->id)>{{ $guru->nama }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <label class="grid gap-1 text-xs font-bold text-slate-600">Tanggal mulai<input name="mulai_pada" type="date" required value="{{ $riwayat->mulai_pada->toDateString() }}" class="h-10 rounded-lg border border-slate-300 px-3 text-sm"></label>
                                <label class="grid gap-1 text-xs font-bold text-slate-600">Tanggal akhir (kosong jika masih berjalan)<input name="berakhir_pada" type="date" value="{{ $riwayat->berakhir_pada?->toDateString() }}" class="h-10 rounded-lg border border-slate-300 px-3 text-sm"></label>
                                <input name="alasan" required minlength="3" maxlength="2000" placeholder="Alasan koreksi" class="h-10 rounded-lg border border-slate-300 px-3 text-sm">
                                <input name="referensi_bukti" required minlength="3" maxlength="1000" placeholder="Referensi bukti" class="h-10 rounded-lg border border-slate-300 px-3 text-sm">
                                <button class="justify-self-start rounded-lg border border-amber-300 px-4 py-2 text-xs font-bold text-amber-800 hover:bg-amber-50">Simpan Koreksi</button>
                            </form>
                        </details>
                        @if ($riwayat->berakhir_pada === null)
                            <form method="POST" action="{{ route('admin.kelas.riwayat-wali-kelas.close', [$kelas, $riwayat]) }}" class="mt-4 grid gap-3 border-t border-slate-100 pt-4">
                                @csrf
                                <label class="grid gap-1 text-xs font-bold text-slate-600">Tanggal akhir<input name="berakhir_pada" type="date" required class="h-10 rounded-lg border border-slate-300 px-3 text-sm"></label>
                                <input name="alasan" required minlength="3" maxlength="2000" placeholder="Alasan penutupan" class="h-10 rounded-lg border border-slate-300 px-3 text-sm">
                                <input name="referensi_bukti" required minlength="3" maxlength="1000" placeholder="Referensi bukti" class="h-10 rounded-lg border border-slate-300 px-3 text-sm">
                                <button class="justify-self-start rounded-lg border border-slate-300 px-4 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50">Tutup Penugasan</button>
                            </form>
                        @endif
                        <details class="mt-3 text-sm">
                            <summary class="cursor-pointer font-semibold text-emerald-700">Lihat audit</summary>
                            <ul class="mt-2 grid gap-2 text-xs text-slate-500">
                                @foreach ($riwayat->audit as $audit)
                                    <li>{{ $audit->created_at->format('d M Y H:i') }} · {{ ucfirst($audit->aksi) }} oleh {{ $audit->user->name }} — {{ $audit->alasan }} ({{ $audit->referensi_bukti }})</li>
                                @endforeach
                            </ul>
                        </details>
                    </article>
                @empty
                    <p class="rounded-xl bg-slate-50 p-4 text-sm text-slate-500">Belum ada riwayat wali kelas untuk kelas ini.</p>
                @endforelse
            </div>
        </div>
    </section>
@endsection
