@props(['title'])
<section {{ $attributes->merge(['class' => 'danger-zone']) }}>
    <h4 class="danger-zone-title">
        <span class="material-symbols-outlined danger-zone-icon" aria-hidden="true">warning</span>
        {{ $title }}
    </h4>
    {{ $slot }}
</section>
