@props(['id' => 'google-signin-btn'])

<div class="relative my-5">
    <div class="absolute inset-0 flex items-center" aria-hidden="true">
        <div class="w-full border-t border-black/10 dark:border-white/10"></div>
    </div>
    <div class="relative flex justify-center text-[11px] font-display uppercase tracking-widest">
        <span class="bg-white dark:bg-[#171717] px-3 text-brand-black/50 dark:text-neutral-400">
            @lang('store.auth_or')
        </span>
    </div>
</div>

<div id="google-signin-error" class="hidden mb-3 p-3 bg-red-50 dark:bg-red-950/40 border border-red-200 dark:border-red-800 text-red-700 dark:text-red-300 text-xs rounded"></div>

<button
    type="button"
    id="{{ $id }}"
    data-default-label="@lang('store.auth_continue_with_google')"
    class="w-full inline-flex items-center justify-center gap-3 px-4 py-3 border border-black/20 dark:border-white/20 bg-white dark:bg-[#1A1A1A] hover:bg-neutral-50 dark:hover:bg-[#222222] text-brand-black dark:text-white text-xs font-display font-bold uppercase tracking-wider transition cursor-pointer"
>
    <svg class="w-4 h-4 shrink-0" viewBox="0 0 24 24" aria-hidden="true">
        <path fill="#4285F4" d="M23.49 12.27c0-.79-.07-1.54-.19-2.27H12v4.51h6.47c-.29 1.48-1.14 2.73-2.4 3.58v3h3.86c2.26-2.09 3.56-5.17 3.56-8.82z"/>
        <path fill="#34A853" d="M12 24c3.24 0 5.95-1.08 7.93-2.91l-3.86-3c-1.08.72-2.45 1.16-4.07 1.16-3.12 0-5.77-2.11-6.72-4.96H1.29v3.09C3.26 21.3 7.31 24 12 24z"/>
        <path fill="#FBBC05" d="M5.28 14.29c-.24-.72-.38-1.49-.38-2.29s.14-1.57.38-2.29V6.62H1.29C.47 8.24 0 10.06 0 12s.47 3.76 1.29 5.38l3.99-3.09z"/>
        <path fill="#EA4335" d="M12 4.75c1.77 0 3.35.61 4.6 1.8l3.42-3.42C17.95 1.19 15.24 0 12 0 7.31 0 3.26 2.7 1.29 6.62l3.99 3.09c.95-2.85 3.6-4.96 6.72-4.96z"/>
    </svg>
    <span data-google-label>@lang('store.auth_continue_with_google')</span>
</button>
