<x-mail::message>
# Welcome to Offerra, {{ $user->name }}

Your account is ready. Here's a good way to start:

* **Add your CV** on your profile. Offerra uses it to score your match for each job and to tailor your CV, letters and interview prep.
* **Add the Chrome extension** to save jobs from LinkedIn, Indeed and other job boards in one click.
* **Track every application** on your board, from saved to offer.

<x-mail::button :url="config('app.frontend_url') . '/dashboard'">
Open your dashboard
</x-mail::button>

Questions? Just reply to this email.

The Offerra team
</x-mail::message>
