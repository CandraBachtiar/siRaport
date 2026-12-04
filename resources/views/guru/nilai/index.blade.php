@extends('layouts.guru-workspace')

@section('title', 'Input Nilai')

@section('content')
    <section class="mx-auto max-w-7xl">
        @if ($analysisReturnUrl)
            <a href="{{ $analysisReturnUrl }}" class="rk-button rk-button-secondary mb-5 inline-flex items-center gap-2" data-analysis-return-link>
                <svg class="size-4" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m11 17-5-5 5-5M6 12h12" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" /></svg>
                Kembali ke Analisis Nilai
            </a>
        @endif
        <div><p class="text-sm font-semibold text-emerald-600">Pembelajaran</p><h1 class="mt-2 text-3xl font-extrabold tracking-tight text-[#102d4b]">Input Nilai</h1><p class="mt-2 max-w-2xl text-sm leading-6 text-slate-500">Pilih periode, mata pelajaran, kelas, dan penilaian, lalu simpan seluruh nilai dalam satu tabel.</p></div>

        <form method="GET" action="{{ route('guru.nilai.index') }}" class="mt-8 grid gap-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm md:grid-cols-2 xl:grid-cols-4" data-score-filter-form>
            <div class="grid gap-2"><label for="tahun_ajaran_id" class="text-sm font-bold text-slate-700">1. Periode Akademik</label><select id="tahun_ajaran_id" name="tahun_ajaran_id" class="rk-field" data-auto-submit data-score-filter="year"><option value="">Pilih periode</option>@foreach ($schoolYears as $schoolYear)<option value="{{ $schoolYear->id }}" @selected($schoolYearId === $schoolYear->id)>{{ $schoolYear->tahun }} &mdash; Semester {{ $schoolYear->semester }}{{ $schoolYear->aktif ? ' (Aktif)' : '' }}</option>@endforeach</select></div>
            <div class="grid gap-2"><label for="mata_pelajaran_id" class="text-sm font-bold text-slate-700">2. Mata Pelajaran</label><select id="mata_pelajaran_id" name="mata_pelajaran_id" class="rk-field" data-auto-submit data-score-filter="subject" @disabled($schoolYearId === 0)><option value="">Pilih mata pelajaran</option>@foreach ($subjects as $subject)<option value="{{ $subject->id }}" @selected($subjectId === $subject->id)>{{ $subject->nama }}</option>@endforeach</select></div>
            <div class="grid gap-2"><label for="kelas_id" class="text-sm font-bold text-slate-700">3. Kelas</label><select id="kelas_id" name="kelas_id" class="rk-field" data-auto-submit data-score-filter="class" @disabled($subjectId === 0)><option value="">Pilih kelas</option>@foreach ($classes as $class)<option value="{{ $class->id }}" @selected($classId === $class->id)>{{ $class->tingkat }} {{ $class->nama }}</option>@endforeach</select></div>
            <div class="grid gap-2"><label for="penilaian_id" class="text-sm font-bold text-slate-700">4. Penilaian</label><select id="penilaian_id" name="penilaian_id" class="rk-field" data-auto-submit data-score-filter="assessment" @disabled($classId === 0)><option value="">Pilih penilaian</option>@foreach ($assessments as $assessment)<option value="{{ $assessment->id }}" @selected($assessmentId === $assessment->id)>{{ $assessment->urutan }}. {{ $assessment->nama }}</option>@endforeach</select></div>
            <noscript><button type="submit" class="rk-button rk-button-primary md:col-span-2 xl:col-span-4">Tampilkan Siswa</button></noscript>
        </form>

        @if ($assignments->isEmpty())
            <div class="mt-6 rounded-2xl border border-slate-200 bg-white px-6 py-14 text-center"><h2 class="font-bold text-slate-700">Belum ada tugas mengajar</h2><p class="mt-2 text-sm text-slate-500">Administrator belum menetapkan kelas dan mata pelajaran untuk akun Anda.</p></div>
        @elseif ($selectedAssessment === null)
            <div class="mt-6 rounded-2xl border border-dashed border-slate-300 bg-white px-6 py-14 text-center"><span class="mx-auto grid size-12 place-items-center rounded-xl bg-blue-50 text-blue-700"><x-nav-icon name="nilai" /></span><h2 class="mt-4 font-bold text-slate-700">Pilih penilaian untuk mulai mengisi nilai</h2><p class="mt-2 text-sm text-slate-500">Pilihan dibuat bertahap agar nilai tidak masuk ke kelas atau mata pelajaran yang salah.</p>@if ($classId > 0 && $assessments->isEmpty())<a href="{{ route('guru.penilaian.create', ['pengampu_id' => $filteredAssignments->first()?->id]) }}" class="rk-button rk-button-primary mt-5">+ Buat Penilaian</a>@endif</div>
        @else
            @if ($errors->any())
                <div class="mt-6 rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-800" role="alert"><p class="font-bold">Nilai belum dapat disimpan.</p><ul class="mt-2 list-disc space-y-1 pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
            @endif

            <div class="mt-6 rounded-2xl border border-blue-200 bg-blue-50 p-5 text-sm text-blue-900"><div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between"><div><strong class="block text-base">{{ $selectedAssessment->nama }}</strong><span>{{ $selectedAssessment->pengampu->mataPelajaran->nama }} &middot; {{ $selectedAssessment->pengampu->kelas->tingkat }} {{ $selectedAssessment->pengampu->kelas->nama }}</span><p class="mt-2 text-xs">Status ini menunjukkan kelengkapan input tugas. Ketercapaian ditinjau dari hasil TP dan KKTP di halaman rekap.</p></div></div></div>
            <div class="mt-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs leading-5 text-slate-600" role="note"><p>Ringkasan pemeriksaan penempatan berdasarkan tanggal penilaian. Pemeriksaan ini administratif dan tidak mengubah roster atau nilai. Konflik perlu diperiksa oleh Admin.</p><div class="mt-2 flex flex-wrap gap-2">@foreach (["MatchesAssignment" => "Sesuai Penempatan", "DifferentClass" => "Tercatat di Kelas Lain", "Unknown" => "Riwayat Belum Tersedia", "Conflict" => "Riwayat Perlu Diperiksa", "DateUnavailable" => "Tanggal Penilaian Belum Tersedia"] as $statusKey => $statusLabel)@if (($placementSummary[$statusKey] ?? 0) > 0)<span class="rounded-full bg-white px-2.5 py-1 text-slate-700">{{ $statusLabel }}: {{ $placementSummary[$statusKey] }}</span>@endif @endforeach</div></div>

            <section class="mt-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" aria-labelledby="nilai-import-title">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div><h2 id="nilai-import-title" class="font-bold text-slate-800">Impor nilai dari Excel</h2><p class="mt-1 text-sm text-slate-500">Template khusus untuk penilaian dan kelas yang sedang dipilih.</p></div>
                    <a href="{{ route('guru.nilai.template', $selectedAssessment) }}" class="rk-button rk-button-secondary">Unduh Template Excel</a>
                </div>
                <form method="POST" action="{{ route('guru.nilai.import.preview', $selectedAssessment) }}" enctype="multipart/form-data" class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end" data-loading-form>
                    @csrf
                    <div class="grid flex-1 gap-2"><label for="nilai-import-file" class="text-sm font-semibold text-slate-700">Pilih file .xlsx atau .xls (maksimal 5 MB)</label><input id="nilai-import-file" name="file" type="file" accept=".xlsx,.xls" required class="rk-field @error('file') border-red-400 @enderror">@error('file')<p class="text-xs text-red-600" role="alert">{{ $message }}</p>@enderror</div>
                    <button type="submit" class="rk-button rk-button-primary"><span data-submit-label>Periksa File</span></button>
                </form>
                <p class="mt-3 text-xs leading-5 text-slate-500">Nilai 0 tetap sah. Sel Nilai yang kosong mempertahankan nilai tersimpan; gunakan input manual di bawah untuk menghapus nilai.</p>
            </section>

            @if ($importHeaderError)
                <div class="mt-4 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800" role="alert">{{ $importHeaderError }}</div>
            @endif

            @if ($importPreview)
                @php
                    $previewRows = collect($importPreview['rows']);
                    $validPreviewCount = $previewRows->where('valid', true)->count();
                    $invalidPreviewCount = $previewRows->where('valid', false)->count();
                    $importablePreviewCount = $previewRows->where('will_import', true)->count();
                @endphp
                <section class="mt-4 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="nilai-import-preview-title">
                    <div class="border-b border-slate-200 bg-slate-50 p-5"><h2 id="nilai-import-preview-title" class="font-bold text-slate-800">Pratinjau impor nilai</h2><p class="mt-1 text-sm text-slate-600">{{ $validPreviewCount }} dari {{ $previewRows->count() }} baris valid; {{ $importablePreviewCount }} nilai terisi akan disimpan; {{ $invalidPreviewCount }} baris bermasalah.</p></div>
                    <div class="overflow-x-auto"><table class="min-w-full divide-y divide-slate-200 text-left text-sm"><thead class="bg-white text-xs font-bold uppercase tracking-wide text-slate-500"><tr><th class="px-4 py-3">Baris</th><th class="px-4 py-3">Siswa (ID &middot; NIS)</th><th class="px-4 py-3">Nilai tersimpan</th><th class="px-4 py-3">Nilai dari file</th><th class="px-4 py-3">Status</th></tr></thead><tbody class="divide-y divide-slate-100">@foreach ($previewRows as $row)<tr class="{{ $row['valid'] ? '' : 'bg-red-50' }}"><td class="px-4 py-3 text-slate-500">{{ $row['row'] }}</td><td class="px-4 py-3"><span class="font-semibold text-slate-800">{{ $row['student_name'] }}</span><span class="block font-mono text-xs text-slate-500">{{ $row['student_id'] ?? '-' }} &middot; {{ $row['nis'] ?: '-' }}</span></td><td class="px-4 py-3">{{ $row['existing_score'] === null ? 'Belum ada' : $row['existing_score'] }}</td><td class="px-4 py-3">{{ $row['score_is_blank'] ? 'Kosong' : ($row['score'] ?? 'Tidak valid') }}</td><td class="px-4 py-3"><span class="font-semibold {{ $row['valid'] ? 'text-emerald-700' : 'text-red-700' }}">{{ $row['message'] }}</span></td></tr>@endforeach</tbody></table></div>
                    @if ($importPreview['can_import'])
                        <form method="POST" action="{{ route('guru.nilai.import.store', $selectedAssessment) }}" class="flex flex-col gap-3 border-t border-slate-200 bg-slate-50 p-5 sm:flex-row sm:items-center sm:justify-between" data-loading-form>@csrf<p class="text-xs text-slate-600">Periksa siswa dan nilai di atas. Baris kosong tidak akan mengubah nilai tersimpan.</p><button type="submit" class="rk-button rk-button-primary"><span data-submit-label>Simpan {{ $importablePreviewCount }} Nilai</span></button></form>
                    @else
                        <div class="border-t border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">Impor belum dapat disimpan. Perbaiki baris bermasalah atau unggah file yang memuat setidaknya satu nilai.</div>
                    @endif
                </section>
            @endif

            <form method="POST" action="{{ route('guru.nilai.update', $selectedAssessment) }}" class="mt-4" data-loading-form>
                @csrf
                @method('PUT')
                @if ($analysisReturnUrl)
                    <input type="hidden" name="return_to" value="analysis">
                    @if ($analysisReturnStudentId !== null)
                        <input type="hidden" name="analysis_siswa_id" value="{{ $analysisReturnStudentId }}">
                    @endif
                @endif
                <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
                            <caption class="sr-only">Daftar siswa dan input nilai untuk {{ $selectedAssessment->nama }}</caption>
                            <thead class="bg-slate-50 text-xs font-bold uppercase tracking-wider text-slate-500"><tr><th class="w-16 px-5 py-4">No</th><th class="px-5 py-4">NIS</th><th class="px-5 py-4">Nama Siswa</th><th class="w-48 px-5 py-4">Nilai</th><th class="px-5 py-4">Status</th></tr></thead>
                            <tbody class="divide-y divide-slate-100">
                                @forelse ($students as $student)
                                    @php
                                        $scoreValue = old('nilai.'.$student->id, $scores->get($student->id)?->nilai);
                                        $hasScore = $scoreValue !== null && $scoreValue !== '';
                                        $scoreErrorKey = 'nilai.'.$student->id;
                                        $scoreHasError = $errors->has($scoreErrorKey);
                                    @endphp
                                    @php
                                        $placementStatus = $placementStatuses->get($student->id);
                                        $canEditScore = $editableStudentIds->contains($student->id);
                                    @endphp
                                    <tr class="hover:bg-slate-50/70"><td class="px-5 py-4 text-slate-400">{{ $loop->iteration }}</td><td class="px-5 py-4 font-mono text-xs text-slate-500">{{ $student->nis }}</td><td class="px-5 py-4 font-bold text-slate-700">{{ $student->nama }}@if (! $canEditScore)<span class="mt-1 block text-xs font-medium text-amber-700">{{ $placementStatus?->name === 'Conflict' ? 'Nilai dikunci: riwayat penempatan bertabrakan.' : ($placementStatus?->name === 'DifferentClass' ? 'Nilai dikunci: penempatan tercatat di kelas lain.' : 'Nilai lama dipertahankan; verifikasi Admin diperlukan sebelum perubahan.') }}</span>@endif</td><td class="px-5 py-3"><input id="score-{{ $student->id }}" name="nilai[{{ $student->id }}]" type="number" min="0" max="100" step="0.01" inputmode="decimal" value="{{ $scoreValue }}" placeholder="0 sampai 100" class="h-11 w-32 rounded-xl border px-3 text-sm font-bold outline-none transition focus:border-emerald-500 focus:ring-4 focus:ring-emerald-500/10 {{ $scoreHasError ? 'border-red-400' : 'border-slate-300' }}" aria-label="Nilai {{ $student->nama }}" @disabled(! $canEditScore) @if ($scoreHasError) aria-invalid="true" aria-describedby="score-error-{{ $student->id }}" @endif data-score-input="{{ $student->id }}">@error($scoreErrorKey)<p id="score-error-{{ $student->id }}" class="mt-1 max-w-44 text-xs font-semibold text-red-600" role="alert">{{ $message }}</p>@enderror</td><td class="px-5 py-4"><span class="inline-flex rounded-full px-2.5 py-1 text-xs font-bold {{ ! $hasScore ? 'bg-slate-100 text-slate-600' : 'bg-emerald-50 text-emerald-700' }}" data-score-status="{{ $student->id }}">{{ ! $hasScore ? 'Belum diisi' : 'Nilai tersimpan' }}</span></td></tr>
                                @empty
                                    <tr><td colspan="5" class="px-5 py-14 text-center"><p class="font-bold text-slate-700">Belum ada siswa di kelas ini</p><p class="mt-1 text-sm text-slate-500">Hubungi administrator sebelum mengisi nilai.</p></td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    @if ($students->isNotEmpty())
                        <div class="flex flex-col-reverse gap-3 border-t border-slate-200 bg-slate-50 px-5 py-4 sm:flex-row sm:items-center sm:justify-between"><p class="text-xs text-slate-500">Kosongkan kolom nilai lalu simpan untuk menghapus nilai yang sudah tersimpan.</p><div class="flex gap-3"><a href="{{ route('guru.nilai.index', ['tahun_ajaran_id' => $schoolYearId, 'mata_pelajaran_id' => $subjectId, 'kelas_id' => $classId]) }}" class="rk-button rk-button-secondary">Batal</a><button type="submit" class="rk-button rk-button-primary"><span data-submit-label>Simpan Nilai</span></button></div></div>
                    @endif
                </div>
            </form>
        @endif
    </section>
@endsection
