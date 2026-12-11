<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div wire:ignore
         x-data="{ control: null, init() { this.control = window.roknReelVideo(this.$el, {{ (int) ($sectionId ?? 0) }}, value => this.$wire.$set(@js($getStatePath()), value, false)) }, destroy() { this.control?.destroy() } }">
    </div>
</x-dynamic-component>
