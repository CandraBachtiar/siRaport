@extends('layouts.guru-workspace')

@section('title', 'Tinjauan Deskripsi Rapor')

@section('content')
    <section class="mx-auto max-w-7xl space-y-6">
        <header>
            <p class="rk-eyebrow">Workspace Wali Kelas</p>
            <h1 class="mt-2 text-3xl font-extrabold text-[#102d4b]">Tinjauan Deskripsi Rapor</h1>
            <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-500">Tinjau deskripsi dari Guru Mapel. Anda dapat mengoreksi, mengembalikannya untuk revisi, atau memvalidasi setelah semua persyaratan terpenuhi.</p>
        </header>

        <div class="mt-7">
            @include('guru.wali.partials.filters', ['filterAction' => route('guru.wali.deskripsi.index')])
        </div>

        <form method="GET" action="{{ route('guru.wali.deskripsi.index') }}" class="grid gap-4 rounded-2xl border border-slate-200 bg-white p-5 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
            <input type="hidden" name="kelas_id" value="{{ $selectedClass?->id }}">
            <input type="hidden" name="tahun_ajaran_id" value="{{ $selectedSchoolYear?->id }}">
            <div>
                <label for="siswa_id" class="text-sm font-semibold text-slate-700">Siswa</label>
                <select id="siswa_id" name="siswa_id" class="rk-field mt-2">
                    @foreach ($studentRows as $row)
                        <option value="{{ $row['student']->id }}" @selected($studentRow && $studentRow['student']->id === $row['student']->id)>{{ $row['student']->nama }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="pengampu_id" class="text-sm font-semibold text-slate-700">Mata pelajaran</label>
                <select id="pengampu_id" name="pengampu_id" class="rk-field mt-2">
                    @foreach ($assignments as $row)
                        <option value="{{ $row->id }}" @selected($subject && $subject['assignment']->is($row))>{{ $row->mataPelajaran->nama }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="rk-button rk-button-primary">Tampilkan</button>
        </form>

        @if ($studentRow && $subject)
            @php
                $description = $subject['description'];
                $statusLabels = [
                    'draft' => 'Draf Guru Mapel',
                    'menunggu_tinjauan' => 'Menunggu tinjauan',
                    'perlu_revisi' => 'Perlu revisi Guru Mapel',
                    'tervalidasi' => $subject['descriptionIsCurrent'] ? 'Tervalidasi' : 'Validasi kedaluwarsa',
                ];
                $canReview = $description && (
                    $description->status === 'menunggu_tinjauan'
                    || ($description->status === 'tervalidasi' && ! $subject['descriptionIsCurrent'])
                );
                $canValidate = $subject['isComplete'] && (
                    $subject['descriptionSourceIsCurrent']
                    || ($description?->status === 'tervalidasi' && ! $subject['descriptionIsCurrent'])
                );
            @endphp

            <div class="grid gap-6 xl:grid-cols-[minmax(0,0.85fr)_minmax(0,1.15fr)]">
                <aside class="grid content-start gap-5">
                    <article class="rounded-2xl border border-slate-200 bg-white p-5">
                        <p class="text-xs font-bold uppercase tracking-wide text-slate-400">Ringkasan hasil belajar</p>
                        <h2 class="mt-2 text-xl font-extrabold text-[#102d4b]">{{ $studentRow['student']->nama }}</h2>
                        <p class="mt-1 text-sm text-slate-500">{{ $subject['assignment']->mataPelajaran->nama }} · {{ $selectedClass?->tingkat }} {{ $selectedClass?->nama }} · {{ $selectedSchoolYear?->tahun }} {{ $selectedSchoolYear?->semester }}</p>
                        <dl class="mt-5 grid grid-cols-2 gap-3 text-sm">
                            <div class="rounded-xl bg-slate-50 p-3"><dt class="text-slate-500">Rata-rata tugas terisi</dt><dd class="mt-1 font-bold">{{ $subject['average'] === null ? '—' : number_format($subject['average'], 2, ',', '.') }}</dd></div>
                            <div class="rounded-xl bg-slate-50 p-3"><dt class="text-slate-500">Nilai belum diisi</dt><dd class="mt-1 font-bold">{{ $subject['missingCount'] }}</dd></div>
                            <div class="rounded-xl bg-slate-50 p-3"><dt class="text-slate-500">Kategori sumatif di bawah KKTP</dt><dd class="mt-1 font-bold">{{ $subject['belowKktpCount'] }}</dd></div>
                            <div class="rounded-xl bg-slate-50 p-3"><dt class="text-slate-500">Tren nilai</dt><dd class="mt-1 font-bold">{{ $subject['trend']['label'] }}</dd></div>
                        </dl>
                    </article>

                    <article class="rounded-2xl border border-blue-200 bg-blue-50 p-5 text-sm leading-6 text-blue-900">
                        <h2 class="font-bold">Rekomendasi sistem</h2>
                        <p class="mt-2">{{ $subject['suggestion'] }}</p>
                    </article>

                    <article class="rounded-2xl border border-slate-200 bg-white p-5">
                        <h2 class="font-bold text-[#102d4b]">Status</h2>
                        <p class="mt-2 text-sm">{{ $description ? ($statusLabels[$description->status] ?? $description->status) : 'Belum ada deskripsi dari Guru Mapel' }}</p>
                        @if ($description?->status === 'perlu_revisi' && $description->catatan_revisi)
                            <p class="mt-3 rounded-xl bg-amber-50 p-3 text-sm text-amber-900"><strong>Catatan revisi:</strong> {{ $description->catatan_revisi }}</p>
                        @endif
                        @if ($description && $description->fingerprint_akademik && ! $subject['descriptionSourceIsCurrent'])
                            <p class="mt-3 rounded-xl bg-amber-50 p-3 text-sm text-amber-900">Data akademik berubah setelah deskripsi dikirim atau divalidasi. Deskripsi tidak dapat digunakan untuk cetak sampai ditinjau dan divalidasi ulang.</p>
                        @endif
                    </article>
                </aside>

                <article class="rounded-2xl border border-slate-200 bg-white p-5 sm:p-6">
                    <h2 class="text-lg font-bold text-[#102d4b]">Deskripsi Guru Mapel</h2>

                    @if ($subject['legacyDescriptions']->isNotEmpty())
                        <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950">
                            <h3 class="font-bold">Kandidat deskripsi lama belum dipetakan otomatis</h3>
                            <p class="mt-1">Seluruh kandidat lama tetap disimpan. Guru Mapel perlu meninjaunya dan mengirim satu deskripsi baru secara eksplisit.</p>
                            <ul class="mt-3 list-inside list-disc space-y-2">
                                @foreach ($subject['legacyDescriptions'] as $legacyDescription)
                                    <li><span class="font-semibold">Sumber nilai #{{ $legacyDescription->nilai_id }}:</span> {{ $legacyDescription->deskripsi_akhir ?: 'Teks deskripsi kosong.' }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if ($description)
                        <div class="mt-4 rounded-xl bg-slate-50 p-4 text-sm leading-6 text-slate-700 whitespace-pre-line">{{ $description->deskripsi_akhir }}</div>
                    @else
                        <p class="mt-4 rounded-xl bg-slate-50 p-4 text-sm text-slate-600">Guru Mapel belum menyimpan atau mengirim deskripsi untuk siswa dan mata pelajaran ini.</p>
                    @endif

                    @if ($canReview)
                        <form method="POST" action="{{ route('guru.wali.deskripsi.update', [$subject['assignment'], $studentRow['student']]) }}" class="mt-5 grid gap-5">
                            @csrf
                            @method('PUT')
                            <div>
                                <label for="deskripsi_akhir" class="text-sm font-semibold text-slate-700">Koreksi deskripsi</label>
                                <textarea id="deskripsi_akhir" name="deskripsi_akhir" rows="9" class="rk-field mt-2 min-h-52" required minlength="20" maxlength="2000">{{ old('deskripsi_akhir', $description->deskripsi_akhir) }}</textarea>
                                @error('deskripsi_akhir')<p class="mt-2 text-sm font-semibold text-red-700" role="alert">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label for="catatan_revisi" class="text-sm font-semibold text-slate-700">Catatan jika dikembalikan untuk revisi</label>
                                <textarea id="catatan_revisi" name="catatan_revisi" rows="3" class="rk-field mt-2" maxlength="2000">{{ old('catatan_revisi') }}</textarea>
                                @error('catatan_revisi')<p class="mt-2 text-sm font-semibold text-red-700" role="alert">{{ $message }}</p>@enderror
                            </div>
                            @error('aksi')<p class="text-sm font-semibold text-red-700" role="alert">{{ $message }}</p>@enderror
                            <div class="flex flex-wrap gap-3">
                                <button type="submit" name="aksi" value="koreksi" class="rk-button rk-button-secondary">Simpan Koreksi</button>
                                <button type="submit" name="aksi" value="kembalikan" class="rk-button rk-button-secondary">Kembalikan untuk Revisi</button>
                                <button type="submit" name="aksi" value="validasi" class="rk-button rk-button-primary" @disabled(! $canValidate)>Validasi Deskripsi</button>
                            </div>
                            @unless ($subject['isComplete'])
                                <p class="text-sm text-amber-800">Validasi belum tersedia karena hasil penilaian mata pelajaran belum lengkap.</p>
                            @endunless
                        </form>
                    @elseif ($description?->status === 'menunggu_tinjauan')
                        <p class="mt-4 rounded-xl bg-amber-50 p-4 text-sm leading-6 text-amber-900">Sumber akademik berubah setelah pengiriman. Minta Guru Mapel memperbarui dan mengirim ulang deskripsi sebelum ditinjau.</p>
                    @else
                        <p class="mt-4 rounded-xl bg-slate-50 p-4 text-sm leading-6 text-slate-600">Tindakan tinjauan tersedia setelah Guru Mapel mengirim deskripsi.</p>
                    @endif

                    @if ($description)
                        <a href="{{ route('guru.wali.rapor.show', ['siswa' => $studentRow['student'], 'tahun_ajaran_id' => $selectedSchoolYear?->id]) }}" class="rk-button rk-button-secondary mt-5">Preview Rapor</a>
                    @endif
                </article>
            </div>
        @else
            <div class="rounded-2xl border border-dashed border-slate-300 bg-white px-6 py-14 text-center text-sm text-slate-500">Pilih kelas, periode, siswa, dan mata pelajaran yang berada dalam kewenangan Anda.</div>
        @endif
    </section>
@endsection
