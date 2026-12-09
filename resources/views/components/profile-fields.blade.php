{{-- Descriere și poză de profil (cont client, producător, echipă; super adminul le editează la oricine). --}}
@props(['user'])
<div class="grid gap-4 sm:grid-cols-[auto_1fr] sm:items-start">
    <div class="flex flex-col items-center gap-2">
        <span class="grid size-24 place-items-center overflow-hidden rounded-full bg-cream font-display text-3xl text-forest ring-1 ring-line">
            @if ($user->avatarUrl())<img src="{{ $user->avatarUrl() }}" alt="" class="size-full object-cover">@else{{ mb_substr((string) $user->first_name, 0, 1) }}{{ mb_substr((string) $user->last_name, 0, 1) }}@endif
        </span>
        @if ($user->avatarUrl())<x-checkbox name="remove_avatar" :label="__('Șterge poza')" />@endif
    </div>
    <div class="space-y-3">
        <x-input name="avatar" type="file" :label="__('Poză de profil')" accept="image/jpeg,image/png,image/webp" :help="__('JPG, PNG sau WEBP, minimum 100×100.')" />
        <x-textarea name="bio" :label="__('Descriere (despre mine)')" :value="$user->bio" rows="3" :help="__('Opțional, maximum 1000 de caractere.')" />
    </div>
</div>
