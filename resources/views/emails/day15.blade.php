<x-mail::message>
# Two weeks in, {{ $user->name }}

You're putting in the work, and it shows.

Offerra's AI tools (CV tailoring, cover letters, proposals and interview prep) run on credits. If you're running low, a paid plan adds more. See what fits on your billing page.

<x-mail::button :url="config('app.frontend_url') . '/dashboard/billing'">
See plans
</x-mail::button>

Whatever plan you're on, we're here to help you get the offer.

The Offerra team
</x-mail::message>
