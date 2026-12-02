<form method="POST" action="{{ $action }}" class="grid gap-6">
    @csrf
    @if ($method !== 'POST')
        @method($method)
    @endif

    <div class="grid gap-6 sm:grid-cols-2">
        <div class="grid gap-2">
            <label for="tahun" class="text-sm font-semibold text-slate-700">Tahun Ajaran</label>
            <input id="tahun" name="tahun" type="text" value="{{ old('tahun', $tahunAjaran?->tahun) }}" required autofocus autocomplete="off" placeholder="Contoh: 2025/2026" class="h-12 rounded-xl border bg-white px-4 text-sm outline-none transition placeholder:text-slate-400 focus:border-emerald-500 focus:ring-4 focus:ring-emerald-500/10 {{ $errors->has('tahun') ? 'border-red-400' : 'border-slate-300' }}" @if ($errors->has('tahun')) aria-invalid="true" aria-describedby="tahun-error" @endif>
            @error('tahun')<p id="tahun-error" class="text-sm font-medium text-red-600" role="alert">{{ $message }}</p>@enderror
        </div>

        <div class="grid gap-2">
            <label for="semester" class="text-sm font-semibold text-slate-700">Semester</label>
            <select id="semester" name="semester" required class="h-12 rounded-xl border bg-white px-4 text-sm outline-none transition focus:border-emerald-500 focus:ring-4 focus:ring-emerald-500/10 {{ $errors->has('semester') ? 'border-red-400' : 'border-slate-300' }}" @if ($errors->has('semester')) aria-invalid="true" aria-describedby="semester-error" @endif>
                <option value="">Pilih semester</option>
                @foreach (['Ganjil', 'Genap'] as $semester)
                    <option value="{{ $semester }}" @selected(old('semester', $tahunAjaran?->semester) === $semester)>{{ $semester }}</option>
                @endforeach
            </select>
            @error('semester')<p id="semester-error" class="text-sm font-medium text-red-600" role="alert">{{ $message }}</p>@enderror
        </div>
    </div>

    @if ($tahunAjaran !== null && ($tahunAjaran->mulai_pada === null || $tahunAjaran->berakhir_pada === null))
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-900" role="status">
            <strong>Periode legacy belum lengkap.</strong>
            <p>Record ini tetap dipertahankan. Lengkapi kedua tanggal hanya berdasarkan kalender akademik resmi sekolah.</p>
        </div>
    @endif

    <div class="grid gap-6 sm:grid-cols-2">
        <div class="grid gap-2">
            <label for="mulai_pada" class="text-sm font-semibold text-slate-700">Tanggal Mulai Periode</label>
            <input id="mulai_pada" name="mulai_pada" type="date" value="{{ old('mulai_pada', $tahunAjaran?->mulai_pada?->toDateString()) }}" @required($method === 'POST' || $tahunAjaran?->mulai_pada !== null || $tahunAjaran?->berakhir_pada !== null) class="h-12 rounded-xl border bg-white px-4 text-sm outline-none transition focus:border-emerald-500 focus:ring-4 focus:ring-emerald-500/10 {{ $errors->has('mulai_pada') ? 'border-red-400' : 'border-slate-300' }}" @if ($errors->has('mulai_pada')) aria-invalid="true" aria-describedby="mulai_pada-error" @endif>
            @error('mulai_pada')<p id="mulai_pada-error" class="text-sm font-medium text-red-600" role="alert">{{ $message }}</p>@enderror
        </div>

        <div class="grid gap-2">
            <label for="berakhir_pada" class="text-sm font-semibold text-slate-700">Tanggal Berakhir Periode</label>
            <input id="berakhir_pada" name="berakhir_pada" type="date" value="{{ old('berakhir_pada', $tahunAjaran?->berakhir_pada?->toDateString()) }}" @required($method === 'POST' || $tahunAjaran?->mulai_pada !== null || $tahunAjaran?->berakhir_pada !== null) class="h-12 rounded-xl border bg-white px-4 text-sm outline-none transition focus:border-emerald-500 focus:ring-4 focus:ring-emerald-500/10 {{ $errors->has('berakhir_pada') ? 'border-red-400' : 'border-slate-300' }}" @if ($errors->has('berakhir_pada')) aria-invalid="true" aria-describedby="berakhir_pada-error" @endif>
            @error('berakhir_pada')<p id="berakhir_pada-error" class="text-sm font-medium text-red-600" role="alert">{{ $message }}</p>@enderror
        </div>
    </div>

    <p class="text-xs leading-5 text-slate-500">Masukkan tanggal kalender akademik resmi untuk semester ini. Tanggal mulai dan berakhir bersifat inklusif dan tidak diisi otomatis.</p>

    <label class="flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4">
        <input id="aktif" name="aktif" type="checkbox" value="1" @checked(old('aktif', $tahunAjaran?->aktif)) class="mt-0.5 size-4 rounded border-slate-300 text-emerald-600 focus:ring-emerald-500" @if ($errors->has('aktif')) aria-invalid="true" aria-describedby="aktif-error" @endif>
        <span><strong class="block text-sm font-bold text-slate-700">Jadikan periode akademik aktif</strong><small class="mt-1 block text-xs leading-5 text-slate-500">Periode terdiri dari tahun ajaran dan semester. Mengaktifkan periode ini akan menonaktifkan periode aktif sebelumnya.</small></span>
    </label>
    @error('aktif')<p id="aktif-error" class="text-sm font-medium text-red-600" role="alert">{{ $message }}</p>@enderror

    <div class="flex flex-col-reverse gap-3 border-t border-slate-200 pt-6 sm:flex-row sm:justify-end">
        <a href="{{ route('admin.tahun-ajaran.index') }}" class="inline-flex h-11 items-center justify-center rounded-xl border border-slate-300 px-5 text-sm font-bold text-slate-700 transition hover:bg-slate-50">Batal</a>
        <button type="submit" class="inline-flex h-11 items-center justify-center rounded-xl bg-emerald-600 px-6 text-sm font-bold text-white shadow-lg shadow-emerald-600/20 transition hover:bg-emerald-700 focus:outline-none focus:ring-4 focus:ring-emerald-500/20">{{ $submitLabel }}</button>
    </div>
</form>
