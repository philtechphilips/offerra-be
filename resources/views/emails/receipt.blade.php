<x-mail::message>
# Payment received

Hi {{ $transaction->user->name }},

Thanks for your purchase. Your payment for the **{{ $transaction->plan->name }}** plan went through, and **{{ number_format($transaction->plan->credits) }} credits** have been added to your account.

<table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="margin: 24px 0; border: 1px solid #E7E7EF; border-radius: 12px; border-collapse: separate; font-size: 14px; line-height: 20px;">
<tr><td colspan="2" style="padding: 14px 16px; border-bottom: 1px solid #E7E7EF; color: #1D1D27; font-weight: 600;">Receipt</td></tr>
<tr><td style="padding: 12px 16px 0; color: #8E8DA0;">Order ID</td><td align="right" style="padding: 12px 16px 0; color: #1D1D27; font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 13px;">{{ $transaction->reference }}</td></tr>
<tr><td style="padding: 8px 16px 0; color: #8E8DA0;">Plan</td><td align="right" style="padding: 8px 16px 0; color: #1D1D27;">{{ $transaction->plan->name }}</td></tr>
<tr><td style="padding: 8px 16px 0; color: #8E8DA0;">Credits added</td><td align="right" style="padding: 8px 16px 0; color: #1D1D27;">{{ number_format($transaction->plan->credits) }}</td></tr>
<tr><td style="padding: 8px 16px 14px; color: #8E8DA0;">Date</td><td align="right" style="padding: 8px 16px 14px; color: #1D1D27;">{{ $transaction->created_at->format('M d, Y H:i') }}</td></tr>
<tr><td style="padding: 14px 16px; border-top: 1px solid #E7E7EF; color: #1D1D27; font-weight: 600;">Amount paid</td><td align="right" style="padding: 14px 16px; border-top: 1px solid #E7E7EF; color: #1D1D27; font-weight: 600;">{{ $transaction->currency }} {{ number_format($transaction->amount, 2) }}</td></tr>
</table>

<x-mail::button :url="config('app.frontend_url') . '/dashboard'">
Open your dashboard
</x-mail::button>

Questions, or don't recognise this payment? Write to us at [hello@offerra.click](mailto:hello@offerra.click).

The Offerra team
</x-mail::message>
