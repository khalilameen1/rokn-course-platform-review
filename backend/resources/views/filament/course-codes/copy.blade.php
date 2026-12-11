<span x-data="{ manual: false, copied: false }">
    <button type="button" aria-label="نسخ كود المنحة" x-on:click.stop="(async () => {
        try {
            await navigator.clipboard.writeText($refs.code.value)
            manual = false
            copied = true
        } catch {
            copied = false
            manual = true
            $nextTick(() => { $refs.code.focus(); $refs.code.select() })
        }
    })()">
        <bdi dir="ltr">{{ $code }}</bdi>
    </button>
    <span role="status" aria-live="polite">
        <span x-cloak x-show="copied">تم النسخ</span>
        <span x-cloak x-show="manual">انسخ الكود المحدد يدويًا</span>
    </span>
    <input x-cloak x-show="manual" x-ref="code" dir="ltr" aria-label="كود المنحة للنسخ اليدوي"
        type="text" readonly value="{{ $code }}" x-on:click.stop="$el.select()" />
</span>
