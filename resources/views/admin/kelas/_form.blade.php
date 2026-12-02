<form method="POST" action="{{ $action }}" class="grid gap-6">
    @csrf
    @if ($method !== 'POST')
        @method($method)
    @endif

    @error('wali_kelas_id')
        <p class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm font-semibold text-red-700" role="alert">{{ $message }}</p>
    @enderror

    <div class="grid gap-6 sm:grid-cols-2">
        <div class="grid gap-2">
            <label for="tingkat" class="text-sm font-semibold text-slate-700">Tingkat</label>
            <input id="tingkat" name="tingkat" type="text" value="{{ old('tingkat', $kelas?->tingkat) }}" required autofocus autocomplete="off" placeholder="Contoh: VII" class="h-12 rounded-xl border bg-white px-4 text-sm outline-none transition placeholder:text-slate-400 focus:border-emerald-500 focus:ring-4 focus:ring-emerald-500/10 {{ $errors->has('tingkat') ? 'border-red-400' : 'border-slate-300' }}" @if ($errors->has('tingkat')) aria-invalid="true" aria-describedby="tingkat-error" @endif>
            @error('tingkat')
                <p id="tingkat-error" class="text-sm font-medium text-red-600" role="alert">{{ $message }}</p>
            @enderror
        </div>

        <div class="grid gap-2">
            <label for="nama" class="text-sm font-semibold text-slate-700">Nama/Rombel</label>
            <input id="nama" name="nama" type="text" value="{{ old('nama', $kelas?->nama) }}" required autocomplete="off" placeholder="Contoh: A" class="h-12 rounded-xl border bg-white px-4 text-sm outline-none transition placeholder:text-slate-400 focus:border-emerald-500 focus:ring-4 focus:ring-emerald-500/10 {{ $errors->has('nama') ? 'border-red-400' : 'border-slate-300' }}" @if ($errors->has('nama')) aria-invalid="true" aria-describedby="nama-error" @endif>
            @error('nama')
                <p id="nama-error" class="text-sm font-medium text-red-600" role="alert">{{ $message }}</p>
            @enderror
        </div>

        @if ($kelas !== null)
            <div class="grid gap-2 sm:col-span-2">
                <span class="text-sm font-semibold text-slate-700">Wali Kelas Saat Ini</span>
                <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-700">
                    {{ $kelas->waliKelas?->nama ?? 'Belum ditentukan' }}
                    <p class="mt-1 text-xs font-normal text-slate-500">Perubahan penugasan dikelola melalui Riwayat Penugasan Wali Kelas di bawah.</p>
                </div>
            </div>
        @else
            <p class="text-sm leading-6 text-slate-500 sm:col-span-2">Kelas baru dibuat tanpa wali kelas. Tetapkan wali setelah kelas tersimpan melalui riwayat penugasan, dengan tahun ajaran dan tanggal yang sah.</p>
        @endif
    </div>

    <div class="flex flex-col-reverse gap-3 border-t border-slate-200 pt-6 sm:flex-row sm:justify-end">
        <a href="{{ route('admin.kelas.index') }}" class="inline-flex h-11 items-center justify-center rounded-xl border border-slate-300 px-5 text-sm font-bold text-slate-700 transition hover:bg-slate-50">Batal</a>
        <button type="submit" class="inline-flex h-11 items-center justify-center rounded-xl bg-emerald-600 px-6 text-sm font-bold text-white shadow-lg shadow-emerald-600/20 transition hover:bg-emerald-700 focus:outline-none focus:ring-4 focus:ring-emerald-500/20">{{ $submitLabel }}</button>
    </div>
</form>
