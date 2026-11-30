<!DOCTYPE html>
<html lang="id" class="h-dvh overflow-hidden lg:h-auto lg:overflow-visible">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Chat Pembeli - {{ $panel === 'staff' ? 'Staf' : 'Admin' }} Nak Mbarep</title>
    <link rel="icon" type="image/png" href="{{ asset('images/logo-nav.png') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Instrument+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        body { font-family: 'Instrument Sans', sans-serif; }
        .chat-scroll::-webkit-scrollbar { width: 5px; }
        .chat-scroll::-webkit-scrollbar-track { background: #f5f5f5; }
        .chat-scroll::-webkit-scrollbar-thumb { background: #d6b5af; border-radius: 4px; }
    </style>
</head>
<body class="bg-[#FAF2EE] text-stone-800 antialiased h-full lg:h-auto flex flex-col lg:flex-row overflow-hidden lg:overflow-visible">

    <!-- Mobile Topbar (< lg) -->
    <header class="lg:hidden bg-[#4D626C] text-white px-4 py-3 flex items-center justify-between sticky top-0 z-40 shadow-sm">
        <div class="flex items-center gap-2">
            <x-store-logo class="h-6 w-6" />
            <span class="font-bold text-base tracking-tight">Nak Mbarep</span>
            <span class="text-[10px] bg-white/20 px-1.5 py-0.5 rounded font-mono uppercase">{{ $panel }}</span>
        </div>
        <a href="{{ $panel === 'staff' ? route('staff.dashboard') : route('admin.dashboard') }}" class="text-xs text-stone-200 hover:text-white">← Kembali</a>
    </header>

    <!-- Desktop Sidebar (>= lg) -->
    <div class="hidden lg:block shrink-0 sticky top-0 h-screen">
        @if ($panel === 'staff')
            @include('staff.partials.sidebar', ['active' => 'chat'])
        @else
            @include('admin.partials.sidebar', ['active' => 'chat'])
        @endif
    </div>

    <!-- Main Content Area -->
    <main class="flex-1 min-h-0 min-w-0 p-3 sm:p-5 lg:p-6 flex flex-col overflow-hidden lg:h-screen">
        
        <!-- Header Info -->
        <div class="mb-3 flex flex-wrap items-center justify-between gap-x-3 gap-y-2 shrink-0">
            <div class="min-w-0">
                <h1 class="text-xl sm:text-2xl font-extrabold text-[#5A121A] tracking-tight flex flex-wrap items-center gap-x-2 gap-y-1">
                    <span>Inbox Chat Pembeli</span>
                    <span id="badgeTotalUnread" class="text-xs px-2.5 py-0.5 rounded-full bg-rose-100 text-rose-800 font-bold whitespace-nowrap shrink-0 {{ $totalUnread > 0 ? '' : 'hidden' }}">
                        {{ $totalUnread }} Belum Dibaca
                    </span>
                </h1>
                <p class="text-xs text-stone-500">Kelola obrolan langsung dan konsultasi pesanan pembeli toko kue.</p>
            </div>
            <div class="flex items-center gap-2 shrink-0">
                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-medium bg-emerald-50 text-emerald-700 border border-emerald-200 whitespace-nowrap">
                    <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse shrink-0"></span>
                    <span>Live Polling</span>
                </span>
            </div>
        </div>

        @if (session('success'))
            <div class="mb-3 p-3 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-semibold shrink-0">
                {{ session('success') }}
            </div>
        @endif

        @if ($errors->any())
            <div class="mb-3 p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 text-xs font-semibold shrink-0">
                {{ $errors->first() }}
            </div>
        @endif

        <!-- Chat Workspace Card (2-Kolom: Daftar Thread di Kiri, Percakapan di Kanan) -->
        <div class="flex-1 bg-white rounded-2xl shadow-xs border border-stone-200/80 flex overflow-hidden min-h-0">
            
            <!-- Kolom Kiri: Daftar Thread Chat -->
            <div id="threadSidebar" class="w-full sm:w-80 lg:w-96 border-r border-stone-200 flex flex-col shrink-0 min-h-0 {{ $activeThread ? 'hidden sm:flex' : 'flex' }}">
                <div class="p-3 border-b border-stone-100 bg-stone-50/60 flex items-center justify-between">
                    <span class="text-xs font-bold text-stone-700 uppercase tracking-wider">Semua Percakapan</span>
                    <span class="text-[11px] text-stone-400 font-mono">{{ $threads->count() }} Kontak</span>
                </div>

                <div id="threadListContainer" class="flex-1 overflow-y-auto overflow-x-hidden overscroll-contain divide-y divide-stone-100 chat-scroll">
                    @include('admin.chat.thread-list', [
                        'threads' => $threads,
                        'activeThread' => $activeThread,
                        'panel' => $panel,
                    ])
                </div>
            </div>

            <!-- Kolom Kanan: Ruang Percakapan Aktif -->
            <div class="flex-1 flex flex-col min-w-0 min-h-0 {{ $activeThread ? 'flex' : 'hidden sm:flex' }}">
                @if ($activeThread)
                    <!-- Top Thread Active Header -->
                    <div class="p-3 sm:px-5 sm:py-3.5 border-b border-stone-200 bg-white flex flex-wrap items-center justify-between gap-x-3 gap-y-2 shrink-0 shadow-2xs">
                        <div class="flex items-center gap-3 min-w-0">
                            <!-- Mobile: buka drawer daftar percakapan -->
                            <button type="button"
                                    id="mobileThreadDrawerOpen"
                                    aria-controls="mobileThreadDrawer"
                                    aria-expanded="false"
                                    aria-label="Buka daftar percakapan"
                                    class="sm:hidden p-1.5 rounded-lg text-stone-500 hover:bg-stone-100 shrink-0 cursor-pointer">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                            </button>
                            <div class="w-9 h-9 rounded-full bg-[#6B0F1A] text-white flex items-center justify-center font-bold text-xs shrink-0">
                                {{ strtoupper(substr($activeThread->customer_name, 0, 1)) }}
                            </div>
                            <div class="min-w-0">
                                <h2 class="text-xs sm:text-sm font-bold text-stone-900 leading-tight truncate">
                                    {{ $activeThread->customer_name }}
                                </h2>
                                <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[11px] text-stone-500 font-mono min-w-0">
                                    <span class="shrink-0 whitespace-nowrap">{{ $activeThread->customer_phone }}</span>
                                    @if ($activeThread->order_code)
                                        <span class="text-[#6B0F1A] font-semibold min-w-0 wrap-anywhere">Terkait Pesanan: #{{ $activeThread->order_code }}</span>
                                    @endif
                                </div>
                            </div>
                        </div>

                        <!-- Info Role Penjawab Saat Ini -->
                        <div class="w-full sm:w-auto text-right shrink-0">
                            <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10px] font-bold whitespace-nowrap {{ auth()->user()->isAdmin() ? 'bg-purple-100 text-purple-800' : 'bg-sky-100 text-sky-800' }}">
                                Menjawab sebagai: {{ auth()->user()->isAdmin() ? 'Admin' : 'Staf - '.auth()->user()->name }}
                            </span>
                        </div>
                    </div>

                    @if ($activeOrder)
                        @php
                            $isAdminClosedOrder = in_array($activeOrder->status, [\App\Enums\StatusPesanan::Batal, \App\Enums\StatusPesanan::Ditolak, \App\Enums\StatusPesanan::Expired], true);
                        @endphp
                        <div class="px-4 py-2.5 border-b border-stone-200 bg-[#FAF2EE]/60 flex flex-wrap items-center justify-between gap-x-2.5 gap-y-2 text-xs shrink-0">
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1 min-w-0 max-w-full">
                                <span class="font-bold text-[#6B0F1A]">{{ \App\Enums\TipePesanan::labelFor($activeOrder->tipe_pesanan) }}</span>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-white border border-stone-200 text-stone-700 shrink-0 whitespace-nowrap">
                                    Status: {{ $activeOrder->status?->label() ?? '-' }}
                                </span>
                                <span class="text-stone-600 font-medium min-w-0 wrap-anywhere">
                                    {{ $activeOrder->items->count() }} item ({{ $activeOrder->items->sum('jumlah') }} pcs) &bull;
                                    <strong class="text-stone-900">Rp{{ number_format($activeOrder->total_harga, 0, ',', '.') }}</strong>
                                </span>
                                @if ($activeOrder->expires_at && $activeOrder->isCustomActive())
                                    <span class="text-[11px] text-amber-700 min-w-0 wrap-anywhere">
                                        &bull; Batas: {{ $activeOrder->expires_at->format('d M Y H:i') }} WIB
                                    </span>
                                @endif
                            </div>

                            <div class="flex flex-wrap items-center gap-2 min-w-0 max-w-full">
                                @if ($activeOrder->status === \App\Enums\StatusPesanan::Pending)
                                    @if ($activeOrder->tipe_pesanan === \App\Enums\TipePesanan::Custom)
                                        <form action="{{ route($panel === 'staff' ? 'staff.chat.approve' : 'admin.chat.approve', $activeThread) }}" method="POST" class="inline">
                                            @csrf
                                            <button type="submit"
                                                    onclick="return confirm('ACC 100% pesanan custom {{ $activeOrder->kode_pesanan }}? Kunci nomor HP akan dilepas.')"
                                                    class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-[11px] font-bold shadow-2xs transition cursor-pointer whitespace-nowrap shrink-0">
                                                ACC 100% Pesanan
                                            </button>
                                        </form>
                                    @endif
                                    <form action="{{ route($panel === 'staff' ? 'staff.chat.cancel' : 'admin.chat.cancel', $activeThread) }}" method="POST" class="inline">
                                        @csrf
                                        <button type="submit"
                                                onclick="return confirm('Batalkan diskusi pesanan {{ $activeOrder->kode_pesanan }}? Kunci nomor HP akan dilepas.')"
                                                class="px-3 py-1.5 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-[11px] font-bold shadow-2xs transition cursor-pointer whitespace-nowrap shrink-0">
                                            Batalkan Diskusi
                                        </button>
                                    </form>
                                @elseif ($activeOrder->status === \App\Enums\StatusPesanan::Proses)
                                    <span class="text-[11px] font-semibold text-emerald-700 whitespace-nowrap">Sudah ACC 100% (Kunci No. HP Dilepas)</span>
                                @elseif ($isAdminClosedOrder)
                                    <span class="text-[11px] font-semibold text-rose-700 whitespace-nowrap">Diskusi Ditutup ({{ $activeOrder->status->label() }})</span>
                                @endif
                            </div>
                        </div>
                    @else
                        @php
                            $isAdminClosedOrder = false;
                        @endphp
                    @endif

                    <!-- Area Pesan -->
                    <div id="adminChatMessagesContainer" class="flex-1 overflow-y-auto overflow-x-hidden overscroll-contain p-4 sm:p-5 space-y-3 bg-[#FAF2EE]/30 chat-scroll">
                        <button type="button"
                                id="adminJumpToLatest"
                                class="hidden sticky bottom-2 z-20 mx-auto mb-2 flex items-center gap-1.5 rounded-full bg-[#6B0F1A] px-3.5 py-1.5 text-[11px] font-bold text-white shadow-lg transition hover:bg-[#520912] cursor-pointer">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19 14l-7 7m0 0l-7-7m7 7V3"/>
                            </svg>
                            Pesan terbaru
                        </button>
                        <div id="adminMessagesList" class="space-y-3 min-w-0 max-w-full">
                            @include('admin.chat.messages', [
                                'activeThread' => $activeThread,
                                'panel' => $panel,
                            ])
                        </div>
                    </div>

                    <!-- Input Balasan -->
                    <div class="p-3 sm:p-4 bg-white border-t border-stone-200 shrink-0">
                        @if (! empty($isAdminClosedOrder))
                            <p class="text-center text-xs text-stone-500 py-1.5">Diskusi pesanan ini telah ditutup/kedaluwarsa sehingga balasan baru dinonaktifkan.</p>
                        @endif
                        <form id="adminReplyForm"
                              action="{{ route($panel === 'staff' ? 'staff.chat.reply' : 'admin.chat.reply', $activeThread, false) }}"
                              method="POST"
                              novalidate
                              class="flex items-center gap-2 {{ ! empty($isAdminClosedOrder) ? 'hidden' : '' }}">
                            @csrf
                            <input type="hidden" id="activeThreadId" value="{{ $activeThread->id }}">
                            <textarea id="adminMessageInput"
                                      name="message"
                                      rows="1"
                                      placeholder="Tulis balasan untuk {{ $activeThread->customer_name }}..."
                                      required
                                      class="flex-1 text-xs sm:text-sm px-4 py-2.5 rounded-xl border border-stone-200 focus:outline-none focus:ring-2 focus:ring-[#6B0F1A]/20 focus:border-[#6B0F1A] resize-none max-h-28"></textarea>
                            <label for="adminImageInput"
                                   title="Pilih foto"
                                   class="cursor-pointer p-2.5 rounded-xl border border-stone-200 text-stone-600 hover:bg-stone-50 shrink-0">
                                <span class="sr-only">Pilih foto</span>
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4-4a2 2 0 012.8 0l3.2 3.2m-2-2 1.2-1.2a2 2 0 012.8 0L20 16m-2-8h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                            </label>
                            <input id="adminImageInput"
                                   name="image"
                                   type="file"
                                   accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                                   class="hidden">
                            <button type="submit"
                                    id="adminSendBtn"
                                    class="p-2.5 sm:px-4 sm:py-2.5 rounded-xl bg-[#6B0F1A] hover:bg-[#520912] active:scale-95 text-white font-semibold text-xs transition shadow-xs flex items-center justify-center gap-1.5 shrink-0">
                                <span class="hidden sm:inline">Balas</span>
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"/></svg>
                            </button>
                        </form>
                        <div id="adminImagePreview" class="hidden mt-2 items-start gap-2">
                            <img id="adminImagePreviewImage" alt="Preview lampiran" class="max-h-20 max-w-24 rounded-lg object-contain">
                            <button id="adminRemoveImage" type="button" class="text-xs text-stone-500 hover:text-rose-700">Hapus foto</button>
                        </div>
                        <p id="adminReplyFeedback" class="hidden mt-2 text-xs" role="status" aria-live="polite"></p>
                    </div>

                @else
                    <!-- State Tidak Ada Thread Dipilih -->
                    <div class="flex-1 flex flex-col items-center justify-center p-8 text-center text-stone-400">
                        <div class="w-16 h-16 rounded-full bg-stone-100 flex items-center justify-center text-stone-300 mb-3">
                            <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/></svg>
                        </div>
                        <h3 class="text-sm font-bold text-stone-700">Pilih Percakapan</h3>
                        <p class="text-xs text-stone-500 mt-1 max-w-sm">
                            Pilih salah satu kontak obrolan dari daftar di sebelah kiri untuk melihat dan membalas pesan pembeli.
                        </p>
                    </div>
                @endif
            </div>

        </div>
    </main>

    @if ($activeThread)
        <!-- Mobile: drawer daftar percakapan -->
        <div id="mobileThreadDrawerBackdrop"
             aria-hidden="true"
             class="fixed inset-0 z-40 bg-black/40 opacity-0 pointer-events-none transition-opacity duration-300 sm:hidden"></div>

        <aside id="mobileThreadDrawer"
               role="dialog"
               aria-modal="true"
               aria-labelledby="mobileThreadDrawerTitle"
               aria-hidden="true"
               class="fixed inset-y-0 left-0 z-50 w-[88vw] max-w-sm bg-white shadow-2xl flex flex-col -translate-x-full transition-transform duration-300 ease-in-out sm:hidden">
            <div class="p-3 border-b border-stone-100 bg-stone-50/60 flex items-center justify-between gap-2 shrink-0">
                <button type="button"
                        id="mobileThreadDrawerClose"
                        aria-label="Tutup daftar percakapan"
                        class="p-1.5 rounded-lg text-stone-500 hover:bg-stone-100 shrink-0 cursor-pointer">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                </button>
                <h2 id="mobileThreadDrawerTitle" class="min-w-0 truncate text-xs font-bold text-stone-700 uppercase tracking-wider">Semua Percakapan</h2>
                <span class="text-[11px] text-stone-400 font-mono shrink-0">{{ $threads->count() }} Kontak</span>
            </div>
            <div id="mobileThreadListContainer" class="flex-1 min-h-0 overflow-y-auto overflow-x-hidden overscroll-contain divide-y divide-stone-100 chat-scroll">
                @include('admin.chat.thread-list', [
                    'threads' => $threads,
                    'activeThread' => $activeThread,
                    'panel' => $panel,
                ])
            </div>
        </aside>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const container = document.getElementById('adminChatMessagesContainer');
            const messagesList = document.getElementById('adminMessagesList');
            const jumpToLatestButton = document.getElementById('adminJumpToLatest');
            const replyForm = document.getElementById('adminReplyForm');
            const messageInput = document.getElementById('adminMessageInput');
            const sendBtn = document.getElementById('adminSendBtn');
            const replyFeedback = document.getElementById('adminReplyFeedback');
            const imageInput = document.getElementById('adminImageInput');
            const imagePreview = document.getElementById('adminImagePreview');
            const imagePreviewImage = document.getElementById('adminImagePreviewImage');
            const removeImageButton = document.getElementById('adminRemoveImage');
            const badgeTotalUnread = document.getElementById('badgeTotalUnread');
            const replyUrl = replyForm.getAttribute('action');
            const messagesUrl = "{{ route($panel === 'staff' ? 'staff.chat.messages' : 'admin.chat.messages', $activeThread, false) }}";
            const threadsUrl = "{{ route($panel === 'staff' ? 'staff.chat.threads' : 'admin.chat.threads', [], false) }}";
            const openThreadDrawerButton = document.getElementById('mobileThreadDrawerOpen');
            const closeThreadDrawerButton = document.getElementById('mobileThreadDrawerClose');
            const threadDrawer = document.getElementById('mobileThreadDrawer');
            const threadDrawerBackdrop = document.getElementById('mobileThreadDrawerBackdrop');

            function openMobileThreadDrawer() {
                if (!threadDrawer || !threadDrawerBackdrop) return;

                threadDrawer.classList.remove('-translate-x-full');
                threadDrawer.classList.add('translate-x-0');
                threadDrawer.setAttribute('aria-hidden', 'false');
                threadDrawerBackdrop.classList.remove('opacity-0', 'pointer-events-none');
                threadDrawerBackdrop.classList.add('opacity-100', 'pointer-events-auto');
                openThreadDrawerButton?.setAttribute('aria-expanded', 'true');
                closeThreadDrawerButton?.focus();
            }

            function closeMobileThreadDrawer() {
                if (!threadDrawer || !threadDrawerBackdrop) return;

                threadDrawer.classList.remove('translate-x-0');
                threadDrawer.classList.add('-translate-x-full');
                threadDrawer.setAttribute('aria-hidden', 'true');
                threadDrawerBackdrop.classList.remove('opacity-100', 'pointer-events-auto');
                threadDrawerBackdrop.classList.add('opacity-0', 'pointer-events-none');
                openThreadDrawerButton?.setAttribute('aria-expanded', 'false');
            }

            openThreadDrawerButton?.addEventListener('click', openMobileThreadDrawer);
            closeThreadDrawerButton?.addEventListener('click', closeMobileThreadDrawer);
            threadDrawerBackdrop?.addEventListener('click', closeMobileThreadDrawer);
            document.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') {
                    closeMobileThreadDrawer();
                }
            });
            document.querySelectorAll('#mobileThreadDrawer .thread-item').forEach(function (item) {
                item.addEventListener('click', closeMobileThreadDrawer);
            });

            function escapeHtml(value) {
                return String(value ?? '')
                    .replace(/&/g, "&amp;")
                    .replace(/</g, "&lt;")
                    .replace(/>/g, "&gt;")
                    .replace(/"/g, "&quot;")
                    .replace(/'/g, "&#039;");
            }

            function displayedMessageId() {
                const ids = Array.from(messagesList.children)
                    .map(element => Number(element.dataset.messageId))
                    .filter(Number.isFinite);

                return ids.length ? Math.max(...ids) : 0;
            }

            let knownLatestMessageId = displayedMessageId();
            let knownMessageCount = messagesList.querySelectorAll('[data-message-id]').length;

            function noteRenderedMessages() {
                knownLatestMessageId = Math.max(knownLatestMessageId, displayedMessageId());
                knownMessageCount = messagesList.querySelectorAll('[data-message-id]').length;
            }

            function isNearLatestMessage() {
                if (!container) return true;

                return container.scrollHeight - container.scrollTop - container.clientHeight < 140;
            }

            function showJumpToLatest() {
                jumpToLatestButton?.classList.remove('hidden');
            }

            function hideJumpToLatest() {
                jumpToLatestButton?.classList.add('hidden');
            }

            function scrollToLatestMessage(force = false) {
                if (!container) return;

                if (!force && !isNearLatestMessage()) {
                    showJumpToLatest();
                    return;
                }

                container.scrollTop = container.scrollHeight;
                hideJumpToLatest();
            }

            function replaceMessagesList(html) {
                const shouldFollowLatest = isNearLatestMessage();
                const previousScrollTop = container?.scrollTop ?? 0;

                messagesList.innerHTML = html;
                noteRenderedMessages();

                if (shouldFollowLatest) {
                    requestAnimationFrame(() => scrollToLatestMessage(true));
                } else {
                    if (container) {
                        container.scrollTop = previousScrollTop;
                    }
                    showJumpToLatest();
                }
            }

            jumpToLatestButton?.addEventListener('click', () => scrollToLatestMessage(true));
            container?.addEventListener('scroll', () => {
                if (isNearLatestMessage()) {
                    hideJumpToLatest();
                }
            }, { passive: true });

            if (replyForm.dataset.handlersAttached === 'true') return;
            replyForm.dataset.handlersAttached = 'true';

            let isSending = false;
            let activePoll = null;
            let imagePreviewUrl = null;

            function clearImagePreview() {
                if (imagePreviewUrl) {
                    URL.revokeObjectURL(imagePreviewUrl);
                    imagePreviewUrl = null;
                }

                imageInput.value = '';
                imagePreviewImage.removeAttribute('src');
                imagePreview.classList.add('hidden');
                imagePreview.classList.remove('flex');
            }

            imageInput.addEventListener('change', function() {
                const image = this.files?.[0];
                if (!image) {
                    clearImagePreview();
                    return;
                }

                if (imagePreviewUrl) {
                    URL.revokeObjectURL(imagePreviewUrl);
                }
                imagePreviewUrl = URL.createObjectURL(image);
                imagePreviewImage.src = imagePreviewUrl;
                imagePreview.classList.remove('hidden');
                imagePreview.classList.add('flex');
            });

            removeImageButton.addEventListener('click', clearImagePreview);

            function setReplyFeedback(message, isError) {
                replyFeedback.textContent = message;
                replyFeedback.classList.toggle('hidden', !message);
                replyFeedback.classList.toggle('text-rose-700', isError);
                replyFeedback.classList.toggle('text-emerald-700', !isError);
            }

            scrollToLatestMessage(true);

            // Auto-expand textarea
            messageInput.addEventListener('input', function() {
                this.style.height = 'auto';
                this.style.height = (this.scrollHeight) + 'px';
            });

            // Enter to submit
            messageInput.addEventListener('keydown', function(e) {
                if (e.key === 'Enter' && !e.shiftKey) {
                    e.preventDefault();
                    if (!isSending) {
                        replyForm.requestSubmit();
                    }
                }
            });

            // Kirim Balasan Admin/Staf
            replyForm.addEventListener('submit', async function(e) {
                e.preventDefault();
                if (isSending) return;

                const text = messageInput.value.trim();
                if (!text && imageInput.files.length === 0) {
                    setReplyFeedback('Pesan balasan tidak boleh kosong.', true);
                    messageInput.focus();
                    return;
                }

                const csrfToken = replyForm.querySelector('input[name="_token"]')?.value;
                if (!csrfToken) {
                    setReplyFeedback('Token keamanan tidak tersedia. Muat ulang halaman lalu coba lagi.', true);
                    console.error('Gagal mengirim balasan: token CSRF tidak ditemukan.');
                    return;
                }

                if (!replyUrl) {
                    setReplyFeedback('Alamat pengiriman tidak tersedia. Muat ulang halaman lalu coba lagi.', true);
                    return;
                }

                const formData = new FormData(replyForm);
                formData.set('message', text);
                isSending = true;
                sendBtn.disabled = true;
                messageInput.disabled = true;
                imageInput.disabled = true;
                setReplyFeedback('', false);

                try {
                    if (activePoll) {
                        await activePoll;
                    }

                    const response = await fetch(replyUrl, {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': csrfToken,
                            'Accept': 'application/json'
                        },
                        body: formData
                    });

                    const contentType = response.headers.get('content-type') || '';
                    const data = contentType.includes('application/json')
                        ? await response.json()
                        : null;

                    if (!response.ok) {
                        const validationMessage = data?.errors?.message?.[0];
                        const imageValidationMessage = data?.errors?.image?.[0];
                        throw new Error(validationMessage || imageValidationMessage || data?.message || `Pengiriman gagal (HTTP ${response.status}). Periksa autentikasi/CSRF atau log server.`);
                    }

                    if (!data?.success || !data.message) {
                        throw new Error(`Respons server tidak valid (HTTP ${response.status}).`);
                    }

                    appendAdminMessage(data.message);
                    scrollToLatestMessage(true);
                    messageInput.value = '';
                    messageInput.style.height = 'auto';
                    clearImagePreview();
                } catch (err) {
                    const isNetworkError = err instanceof TypeError && /network|fetch/i.test(err.message);
                    const errorMessage = isNetworkError
                        ? 'Koneksi ke server terputus. Teks balasan tetap ada; periksa jaringan lalu coba kirim lagi.'
                        : (err.message || 'Balasan gagal dikirim. Teks balasan tetap ada; silakan coba lagi.');
                    setReplyFeedback(errorMessage, true);
                    console.error('Gagal mengirim balasan:', err);
                } finally {
                    isSending = false;
                    sendBtn.disabled = false;
                    messageInput.disabled = false;
                    imageInput.disabled = false;
                    messageInput.focus();
                }
            });

            function renderAdminReadStatusHtml(isRead) {
                if (isRead) {
                    return `<span class="read-status inline-flex items-center gap-0.5 text-sky-300 font-medium" data-is-read="1">
                        <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M2 12l5 5L17 7M9 12l5 5L22 7"/>
                        </svg>
                        <span>Dibaca</span>
                    </span>`;
                }

                return `<span class="read-status inline-flex items-center gap-0.5 text-rose-200/80" data-is-read="0">
                    <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/>
                    </svg>
                    <span>Terkirim</span>
                </span>`;
            }

            function appendAdminMessage(msg) {
                if (document.getElementById('admin-msg-' + msg.id)) return;

                const wrapper = document.createElement('div');
                wrapper.id = 'admin-msg-' + msg.id;
                wrapper.dataset.messageId = String(msg.id);

                if (msg.is_system) {
                    wrapper.className = 'flex justify-center';
                    const sanitizedSystemMsg = escapeHtml(msg.message);
                    wrapper.innerHTML = `<div class="max-w-xl rounded-2xl px-4 py-2 text-[11px] sm:text-xs bg-amber-50 text-amber-900 border border-amber-200/80 text-center shadow-2xs"><p class="whitespace-pre-wrap leading-relaxed">${sanitizedSystemMsg}</p><span class="block text-[10px] text-amber-700/70 mt-0.5">${msg.created_at} WIB</span></div>`;
                    const nextMessage = Array.from(messagesList.children).find(
                        messageElement => Number(messageElement.dataset.messageId) > Number(msg.id)
                    );
                    messagesList.insertBefore(wrapper, nextMessage || null);
                    noteRenderedMessages();
                    return;
                }

                wrapper.className = 'flex flex-col ' + (msg.is_internal ? 'items-end' : 'items-start');

                const bubble = document.createElement('div');
                bubble.className = 'max-w-[85%] sm:max-w-[75%] rounded-2xl px-4 py-2.5 text-xs sm:text-sm shadow-2xs break-words ' +
                    (msg.is_internal ? 'bg-[#6B0F1A] text-white rounded-br-xs' : 'bg-white text-stone-800 border border-stone-200 rounded-bl-xs');

                let html = '';
                if (msg.is_internal) {
                    const badgeClass = msg.sender_type === 'admin'
                        ? 'bg-purple-900/60 text-purple-200 border border-purple-400/30'
                        : 'bg-sky-900/60 text-sky-200 border border-sky-400/30';

                    html += `<div class="flex items-center gap-1.5 mb-1 pb-1 border-b border-white/10">
                        <span class="font-bold text-[11px] text-amber-200">${escapeHtml(msg.sender_name)}</span>
                        <span class="text-[9px] px-1.5 py-0.2 rounded ${badgeClass}">${escapeHtml(msg.sender_badge)}</span>
                    </div>`;
                } else {
                    html += `<div class="flex items-center gap-1.5 mb-1 pb-1 border-b border-stone-100">
                        <span class="font-bold text-[11px] text-stone-900">${escapeHtml(msg.sender_name)}</span>
                        <span class="text-[9px] px-1.5 py-0.2 bg-stone-100 text-stone-600 font-medium rounded">Pembeli</span>
                    </div>`;
                }

                if (msg.attachment_url) {
                    html += `<a href="${msg.attachment_url}" target="_blank" rel="noopener">
                                <img src="${msg.attachment_url}" alt="Lampiran chat" loading="lazy" class="mb-2 max-h-64 max-w-full rounded-lg object-contain">
                             </a>`;
                }
                if (msg.message) {
                    html += `<p class="whitespace-pre-wrap leading-relaxed">${escapeHtml(msg.message)}</p>`;
                }
                const readStatusHtml = msg.is_internal ? renderAdminReadStatusHtml(Boolean(msg.is_read)) : '';
                html += `<div class="text-[10px] mt-1 flex items-center justify-end gap-1.5 ${msg.is_internal ? 'text-rose-200' : 'text-stone-400'}"><span>${msg.created_at} WIB</span>${readStatusHtml}</div>`;

                bubble.innerHTML = html;
                wrapper.appendChild(bubble);
                const nextMessage = Array.from(messagesList.children).find(
                    messageElement => Number(messageElement.dataset.messageId) > Number(msg.id)
                );
                messagesList.insertBefore(wrapper, nextMessage || null);
                noteRenderedMessages();
            }

            // Polling Pesan Aktif & Sidebar Threads tiap 3.5 detik
            async function pollChat() {
                if (isSending || activePoll) return;

                const pollRequest = (async function() {
                    try {
                        // 1. Ambil pesan baru thread aktif menggunakan cursor id numerik
                        const cursor = displayedMessageId();
                        const cursorTarget = cursor > 0 ? `${messagesUrl}?last_id=${cursor}` : messagesUrl;
                        const resMsg = await fetch(cursorTarget, {
                            headers: { 'Accept': 'application/json' }
                        });
                        if (!resMsg.ok) {
                            throw new Error(`Polling pesan gagal (HTTP ${resMsg.status}).`);
                        }

                        const data = await resMsg.json();
                        const responseLatestId = Number(data.latest_message_id ?? 0);
                        const responseMessageCount = Number(data.message_count ?? knownMessageCount);
                        const hasNewSnapshot = responseLatestId > knownLatestMessageId
                            || (Number.isFinite(responseMessageCount) && responseMessageCount !== knownMessageCount);

                        if (hasNewSnapshot && typeof data.messages_html === 'string') {
                            // Hanya daftar pesan thread aktif yang diganti; textarea balasan tetap utuh.
                            replaceMessagesList(data.messages_html);
                        } else if (Array.isArray(data.messages) && data.messages.length > 0) {
                            let hasNew = false;
                            data.messages.forEach(msg => {
                                const existingEl = document.getElementById('admin-msg-' + msg.id);
                                if (!existingEl) {
                                    appendAdminMessage(msg);
                                    hasNew = true;
                                } else if (msg.is_internal && msg.is_read) {
                                    const statusEl = existingEl.querySelector('.read-status');
                                    if (statusEl && statusEl.dataset.isRead !== '1') {
                                        statusEl.outerHTML = renderAdminReadStatusHtml(true);
                                    }
                                }
                            });
                            if (hasNew) {
                                scrollToLatestMessage();
                            }
                            noteRenderedMessages();
                        }

                        if (Number.isFinite(responseLatestId)) {
                            knownLatestMessageId = Math.max(knownLatestMessageId, responseLatestId);
                        }
                        if (Number.isFinite(responseMessageCount)) {
                            knownMessageCount = responseMessageCount;
                        }
                        if (Array.isArray(data.read_message_ids)) {
                            data.read_message_ids.forEach(id => {
                                const existingEl = document.getElementById('admin-msg-' + id);
                                if (!existingEl) return;

                                const statusEl = existingEl.querySelector('.read-status');
                                if (statusEl && statusEl.dataset.isRead !== '1') {
                                    statusEl.outerHTML = renderAdminReadStatusHtml(true);
                                }
                            });
                        }

                        // 2. Ambil update status sidebar threads
                        const resThreads = await fetch(threadsUrl, {
                            headers: { 'Accept': 'application/json' }
                        });
                        if (!resThreads.ok) {
                            throw new Error(`Polling daftar percakapan gagal (HTTP ${resThreads.status}).`);
                        }

                        const threadsData = await resThreads.json();
                        if (badgeTotalUnread) {
                            if (threadsData.total_unread > 0) {
                                badgeTotalUnread.textContent = `${threadsData.total_unread} Belum Dibaca`;
                                badgeTotalUnread.classList.remove('hidden');
                            } else {
                                badgeTotalUnread.classList.add('hidden');
                            }
                        }
                        if (threadsData.threads) {
                            threadsData.threads.forEach(t => {
                                document.querySelectorAll(`.thread-item[data-thread-id="${t.id}"]`).forEach(item => {
                                    const badge = item.querySelector('.thread-badge');
                                    const lastMsg = item.querySelector('.thread-last-message');
                                    const time = item.querySelector('.thread-time');
                                    if (badge) {
                                        if (t.unread_admin_count > 0) {
                                            badge.textContent = t.unread_admin_count;
                                            badge.classList.remove('hidden');
                                        } else {
                                            badge.classList.add('hidden');
                                        }
                                    }
                                    if (lastMsg && t.last_message) lastMsg.textContent = t.last_message;
                                    if (time && t.last_message_time) time.textContent = t.last_message_time;
                                });
                            });
                        }
                    } catch (e) {
                        console.warn('Polling chat gagal; akan dicoba kembali:', e);
                    }
                })();

                activePoll = pollRequest;
                try {
                    await pollRequest;
                } finally {
                    if (activePoll === pollRequest) {
                        activePoll = null;
                    }
                }
            }

            setInterval(pollChat, 3500);
        });
    </script>
    @endif

</body>
</html>
