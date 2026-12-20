<x-mail::message>
# More credits requested

{{ $requester->name }} ({{ $requester->email }}) has run out of credits in **{{ $organization->name }}** and is asking for more.

Their balance is {{ rtrim(rtrim(number_format((float) ($balance['balance'] ?? 0), 2), '0'), '.') }} credits. Credits reset on {{ \Illuminate\Support\Carbon::parse($balance['resets_at'])->format('M j, Y') }}.

<x-mail::button :url="$creditsUrl">
Open credits
</x-mail::button>

Thanks,<br>
RE-Account
</x-mail::message>
