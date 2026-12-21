<x-mail::message>
# How's your first day going, {{ $user->name }}?

If you haven't added your CV yet, now is a good time. Offerra uses it for your match score on every job, and to tailor your CV, cover letters and interview prep.

<x-mail::button :url="config('app.frontend_url') . '/dashboard/profile'">
Add your CV
</x-mail::button>

Already done? Open a job post with the Offerra extension and it pulls in the role for you, with no copy and paste.

We're rooting for you,<br>
The Offerra team
</x-mail::message>
