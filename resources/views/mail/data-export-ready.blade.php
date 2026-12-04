<x-mail::message>
# Your data export is ready

Hello {{ $name }}, the copy of your {{ config('app.name') }} data you asked for is ready to download.

<x-mail::button :url="$url">
Open Settings to download
</x-mail::button>

You need to be signed in to download it.
@if ($expiresAt)
The file is removed on {{ $expiresAt }}.
@endif

If you did not ask for this, change your password and tell us.

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
