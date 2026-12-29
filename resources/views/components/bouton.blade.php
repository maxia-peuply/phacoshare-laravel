@props(['de'])
{{-- <x-phacoshare::bouton :de="$recette" class="...">Partager</x-phacoshare::bouton>. Visible seulement pour qui peut partager. --}}
@php
    $phaco = app(\PhacoShare\Laravel\PhacoShare::class)->pourBouton($de);
@endphp
@if ($phaco)
<button type="button" {{ $attributes }} data-phaco="{{ $phaco }}">{{ $slot }}</button>
{{ app(\PhacoShare\Laravel\PhacoShare::class)->script() }}
@endif
