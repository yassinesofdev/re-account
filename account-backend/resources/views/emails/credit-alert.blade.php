<x-mail::message>
# {{ $threshold >= 100 ? 'Credits used up' : "{$threshold}% of credits used" }}

Hi {{ $recipientName }},

{{ $orgName ? "{$orgName} has" : "You've" }} used {{ $threshold >= 100 ? 'all' : "{$threshold}%" }} of the credits available this credit month. {{ $balance > 0 ? 'About '.rtrim(rtrim(number_format($balance, 2), '0'), '.').' credits are left.' : 'AI features stop until credits are added or the month resets.' }}

Monthly credits reset on {{ \Illuminate\Support\Carbon::parse($resetsAt)->format('M j, Y') }}.

<x-mail::button :url="$creditsUrl">
Open credits
</x-mail::button>

Thanks,<br>
RE-Account
</x-mail::message>
