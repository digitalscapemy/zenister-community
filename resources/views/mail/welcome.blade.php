<x-mail::message>
# Welcome, {{ $name }}

Your {{ config('app.name') }} account is ready. Three steps take you to a first post that publishes itself:

1. **Name your workspace** and set its timezone, so times mean what you expect.
2. **Connect a channel.** Pick any of the 14 platforms.
3. **Write a post** and choose when it goes out.

Plan walks you through them the first time you open it, and you can skip any step.

<x-mail::button :url="$planUrl">
Open Plan
</x-mail::button>

@if ($support)
Stuck on something? Write to [{{ $support }}](mailto:{{ $support }}).
@endif

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
