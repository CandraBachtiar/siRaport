@extends('layouts.guru-workspace')

@section('title', 'Deskripsi Hasil Belajar')

@section('content')
    <section class="mx-auto max-w-7xl space-y-6">
        <header>
            <p class="rk-eyebrow">Workspace Guru Mapel</p>
            <h1 class="mt-2 text-3xl font-extrabold text-[#102d4b]">Deskripsi Hasil Belajar</h1>
            <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-500">Susun deskripsi berdasarkan hasil belajar pada penugasan Anda, simpan sebagai draf, lalu kirim kepada Wali Kelas untuk ditinjau.</p>
        </header>

        <form method="GET" action="{{ route('guru.mapel.deskripsi.index') }}" class="grid gap-4 rounded-2xl border border-slate-200 bg-white p-5 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
            <div>
                <label for="pengampu_id" class="text-sm font-semibold text-slate-700">Kelas, mata pelajaran, dan periode</label>
                <select id="pengampu_id" name="pengampu_id" class="rk-field mt-2" required>
                    @foreach ($assignments as $row)
                        <option value="{{ $row->id }}" @selected($assignment?->is($row))>{{ $row->kelas->tingkat }} {{ $row->kelas->nama }} · {{ $row->mataPelajaran->nama }} · {{ $row->tahunAjaran->tahun }} {{ $row->tahunAjaran->semester }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="siswa_id" class="text-sm font-semibold text-slate-700">Siswa</label>
                <select id="siswa_id" name="siswa_id" class="rk-field mt-2">
                    @foreach ($studentRows as $row)
                        <option value="{{ $row['student']->id }}" @selected($selectedStudent?->is($row['student']))>{{ $row['student']->nama }} · {{ $row['student']->nis }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="rk-button rk-button-primary">Tampilkan</button>
        </form>

        @if ($assignment && $selectedStudent && $subject)
            @php
                $description = $subject['description'];
                $statusLabels = [
                    'draft' => 'Draf',
                    'menunggu_tinjauan' => 'Menunggu tinjauan Wali Kelas',
                    'perlu_revisi' => 'Perlu revisi',
                    'tervalidasi' => $subject['descriptionIsCurrent'] ? 'Tervalidasi' : 'Validasi kedaluwarsa',
                ];
                $canEdit = $description === null
                    || in_array($description->status, ['draft', 'perlu_revisi'], true)
                    || ($description->status === 'tervalidasi' && ! $subject['descriptionIsCurrent']);
            @endphp

            <div class="grid gap-6 xl:grid-cols-[minmax(0,0.85fr)_minmax(0,1.15fr)]">
                <aside class="grid content-start gap-5">
                    <article class="rounded-2xl border border-slate-200 bg-white p-5">
                        <p class="text-xs font-bold uppercase tracking-wide text-slate-400">Ringkasan siswa</p>
                        <h2 class="mt-2 text-xl font-extrabold text-[#102d4b]">{{ $selectedStudent->nama }}</h2>
                        <p class="mt-1 text-sm text-slate-500">{{ $assignment->mataPelajaran->nama }} · {{ $assignment->kelas->tingkat }} {{ $assignment->kelas->nama }} · {{ $assignment->tahunAjaran->tahun }} {{ $assignment->tahunAjaran->semester }}</p>
                        <dl class="mt-5 grid grid-cols-2 gap-3 text-sm">
                            <div class="rounded-xl bg-slate-50 p-3"><dt class="text-slate-500">Rata-rata tugas terisi</dt><dd class="mt-1 font-bold">{{ $subject['average'] === null ? '—' : number_format($subject['average'], 2, ',', '.') }}</dd></div>
                            <div class="rounded-xl bg-slate-50 p-3"><dt class="text-slate-500">Nilai belum diisi</dt><dd class="mt-1 font-bold">{{ $subject['missingCount'] }}</dd></div>
                            <div class="rounded-xl bg-slate-50 p-3"><dt class="text-slate-500">Kategori sumatif di bawah KKTP</dt><dd class="mt-1 font-bold">{{ $subject['belowKktpCount'] }}</dd></div>
                            <div class="rounded-xl bg-slate-50 p-3"><dt class="text-slate-500">Tren nilai</dt><dd class="mt-1 font-bold">{{ $subject['trend']['label'] }}</dd></div>
                        </dl>
                        <p class="mt-3 text-xs leading-5 text-slate-500">Ringkasan tugas bukan nilai akhir mata pelajaran. Rekomendasi sistem membantu peninjauan dan tidak menjadi keputusan otomatis.</p>
                    </article>

                    <article class="rounded-2xl border border-blue-200 bg-blue-50 p-5 text-sm leading-6 text-blue-900">
                        <h2 class="font-bold">Rekomendasi berdasarkan data akademik</h2>
                        <p class="mt-2">{{ $subject['suggestion'] }}</p>
                    </article>

                    <article class="rounded-2xl border border-slate-200 bg-white p-5">
                        <h2 class="font-bold text-[#102d4b]">Status deskripsi</h2>
                        <p class="mt-2 text-sm">{{ $description ? ($statusLabels[$description->status] ?? $description->status) : 'Belum ada draf' }}</p>
                        @if ($description?->status === 'perlu_revisi' && $description->catatan_revisi)
                            <p class="mt-3 rounded-xl bg-amber-50 p-3 text-sm text-amber-900"><strong>Catatan Wali Kelas:</strong> {{ $description->catatan_revisi }}</p>
                        @endif
                        @if ($description?->status === 'menunggu_tinjauan')
                            <p class="mt-2 text-xs text-slate-500">Deskripsi sudah dikirim dan menunggu tinjauan Wali Kelas.</p>
                        @endif
                    </article>
                </aside>

                <article class="rounded-2xl border border-slate-200 bg-white p-5 sm:p-6">
                    <h2 class="text-lg font-bold text-[#102d4b]">Tulis deskripsi</h2>
                    @if ($subject['legacyDescriptions']->isNotEmpty())
                        <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950">
                            <h3 class="font-bold">Ditemukan beberapa deskripsi lama yang belum dapat dipetakan secara tunggal</h3>
                            <p class="mt-1">Tidak ada teks lama yang dipilih otomatis. Tinjau semua kandidat berikut dan susun deskripsi baru sebelum mengirim.</p>
                            <ul class="mt-3 list-inside list-disc space-y-2">
                                @foreach ($subject['legacyDescriptions'] as $legacyDescription)
                                    <li><span class="font-semibold">Sumber nilai #{{ $legacyDescription->nilai_id }}:</span> {{ $legacyDescription->deskripsi_akhir ?: 'Teks deskripsi kosong.' }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if ($canEdit)
                        <form method="POST" action="{{ route('guru.mapel.deskripsi.update', [$assignment, $selectedStudent]) }}" class="mt-5 grid gap-5">
                            @csrf
                            @method('PUT')
                            <div>
                                <label for="deskripsi_akhir" class="text-sm font-semibold text-slate-700">Deskripsi untuk ditinjau</label>
                                <textarea id="deskripsi_akhir" name="deskripsi_akhir" rows="9" class="rk-field mt-2 min-h-52" required minlength="20" maxlength="2000">{{ old('deskripsi_akhir', $description?->deskripsi_akhir ?? $subject['suggestion']) }}</textarea>
                                @error('deskripsi_akhir')<p class="mt-2 text-sm font-semibold text-red-700" role="alert">{{ $message }}</p>@enderror
                            </div>
                            @if ($subject['legacyDescriptions']->isNotEmpty())
                                <label class="flex items-start gap-3 text-sm leading-6 text-slate-700"><input type="checkbox" name="legacy_diperiksa" value="1" class="mt-1 rounded border-slate-300"><span>Saya sudah meninjau semua kandidat deskripsi lama di atas.</span></label>
                                @error('legacy_diperiksa')<p class="text-sm font-semibold text-red-700" role="alert">{{ $message }}</p>@enderror
                            @endif
                            <div class="flex flex-wrap gap-3">
                                <button type="submit" name="aksi" value="simpan_draf" class="rk-button rk-button-secondary">Simpan Draf</button>
                                <button type="submit" name="aksi" value="kirim" class="rk-button rk-button-primary">Kirim ke Wali Kelas</button>
                            </div>
                        </form>
                    @else
                        <p class="mt-4 rounded-xl bg-slate-50 p-4 text-sm leading-6 text-slate-600">Deskripsi tidak dapat diedit selama menunggu tinjauan atau selama validasi masih sesuai. Wali Kelas dapat meminta revisi jika diperlukan.</p>
                    @endif
                </article>
            </div>
        @elseif ($assignments->isEmpty())
            <div class="rounded-2xl border border-dashed border-slate-300 bg-white px-6 py-14 text-center text-sm text-slate-500">Belum ada penugasan mata pelajaran yang dapat dikelola.</div>
        @else
            <div class="rounded-2xl border border-dashed border-slate-300 bg-white px-6 py-14 text-center text-sm text-slate-500">Belum ada siswa yang memenuhi roster terverifikasi pada penugasan ini.</div>
        @endif
    </section>
@endsection
