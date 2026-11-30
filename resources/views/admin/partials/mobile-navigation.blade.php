@props(['active' => 'dashboard'])

<!-- Navigation Menu -->
<nav class="p-4 space-y-1.5 flex-1">
    @include('admin.partials.navigation', ['active' => $active, 'mobile' => true])
</nav>

<!-- Bottom Actions -->
<div class="p-4 border-t border-white/10 space-y-2 mt-auto shrink-0">
    <a href="{{ route('admin.profile.edit') }}"
       class="flex items-center justify-between px-3.5 py-2.5 rounded-xl bg-white/5 hover:bg-white/10 text-stone-200 text-xs font-medium transition-colors">
        <div class="flex items-center gap-2.5 min-w-0">
            <div class="w-7 h-7 rounded-full bg-stone-700/80 border border-white/20 flex items-center justify-center font-bold text-white text-xs shrink-0">
                {{ strtoupper(substr(auth()->user()->name ?? 'A', 0, 1)) }}
            </div>
            <div class="min-w-0 truncate text-left">
                <p class="text-xs font-semibold text-white truncate">{{ auth()->user()->name ?? 'Admin' }}</p>
                <p class="text-[10px] text-stone-400 capitalize truncate">{{ auth()->user()->role ?? 'admin' }}</p>
            </div>
        </div>
        <span class="text-stone-400 text-xs">Profil →</span>
    </a>

    <a href="{{ route('customer.index') }}" target="_blank"
       class="block text-center py-2 text-xs text-stone-200 bg-white/10 rounded-lg">
        Lihat Web Toko ↗
    </a>
    <div class="flex items-center gap-2">
        @if (auth()->user()?->isAdmin())
            <a href="{{ route('admin.logs.index') }}"
               class="flex-1 py-2 text-xs text-amber-200 hover:bg-white/10 rounded-lg text-center font-medium border border-amber-300/20">
                Log Aktivitas
            </a>
        @endif
        <form action="{{ route('logout') }}" method="POST" class="{{ auth()->user()?->isAdmin() ? 'flex-1' : 'w-full' }}">
            @csrf
            <button type="submit" class="w-full py-2 text-xs text-rose-300 hover:bg-rose-950/30 rounded-lg text-center font-medium">
                Keluar (Logout)
            </button>
        </form>
    </div>
</div>
