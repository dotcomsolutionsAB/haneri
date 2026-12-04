@php
    $cartTotal = collect($items)->sum(fn ($i) => (float) ($i['total'] ?? 0));
    $offerTotal = $discountPercent ? round($cartTotal * (1 - $discountPercent / 100), 2) : null;
    $productName = $items[0]['name'] ?? 'your Haneri fan';
    $expiresText = $couponExpiresAt?->timezone(config('app.timezone'))->format('d M Y, h:i A');
@endphp

@extends('emails.layout')

@section('documentTitle', $siteName)

@section('title')
{{ $stage === 3 ? 'An exclusive ' . $discountPercent . '% offer for you!' : ($stage === 2 ? 'Still considering ' . $productName . '?' : 'Your perfect fan is still in your cart.') }}
@endsection

@section('content')
<h2 style="color:#005D5A; margin-top:0;">Hello {{ $user->name }},</h2>

@if ($stage === 3)
    <p>Make your Haneri purchase even more rewarding with an exclusive <strong>{{ $discountPercent }}%</strong> discount.</p>
@elseif ($stage === 2)
    <p>If you have questions about product features, performance or choosing the right fan, our team is here to help. Resume your purchase whenever you're ready.</p>
@else
    <p>Your selected Haneri products are waiting for you! Complete your purchase and bring home thoughtfully engineered comfort.</p>
@endif

<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse; margin:10px 0 20px 0;">
    <thead>
    <tr>
        <th align="left" style="padding:12px; border-bottom:2px solid #005D5A; color:#005D5A;">Product</th>
        <th align="left" style="padding:12px; border-bottom:2px solid #005D5A; color:#005D5A;">Variant</th>
        <th align="center" style="padding:12px; border-bottom:2px solid #005D5A; color:#005D5A;">Qty</th>
        <th align="right" style="padding:12px; border-bottom:2px solid #005D5A; color:#005D5A;">Price</th>
    </tr>
    </thead>
    <tbody>
    @foreach ($items as $item)
        <tr>
            <td style="padding:10px; border-bottom:1px solid #e6e6e6;">{{ $item['name'] }}</td>
            <td style="padding:10px; border-bottom:1px solid #e6e6e6;">{{ $item['variant'] ?? '-' }}</td>
            <td style="padding:10px; border-bottom:1px solid #e6e6e6;" align="center">{{ $item['qty'] }}</td>
            <td style="padding:10px; border-bottom:1px solid #e6e6e6;" align="right">₹ {{ number_format((float) $item['total'], 2) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>

@if ($stage === 3)
    <div style="background-color:#dff2f0; border-left:4px solid #005D5A; padding:15px; margin:20px 0;">
        <p style="margin:0 0 6px 0;"><strong>Cart Value:</strong> ₹{{ number_format($cartTotal, 2) }}</p>
        <p style="margin:0 0 6px 0;"><strong>Offer Price:</strong> ₹{{ number_format((float) $offerTotal, 2) }}</p>
        <p style="margin:0;"><strong>Offer valid until:</strong> {{ $expiresText }}</p>
    </div>
    <p>Click below to automatically apply your discount and complete your purchase.</p>
@endif

<p style="margin:22px 0;">
    @if ($stage === 3)
        <a href="{{ $cartUrl }}" style="display:inline-block; background-color:#CA5D27; color:#ffffff; padding:12px 22px; text-decoration:none; border-radius:6px; font-weight:600;">Claim Your Offer</a>
    @elseif ($stage === 2)
        <a href="{{ $cartUrl }}" style="display:inline-block; background-color:#CA5D27; color:#ffffff; padding:12px 22px; text-decoration:none; border-radius:6px; font-weight:600;">Resume Purchase</a>
        &nbsp;
        <a href="mailto:{{ $supportEmail }}" style="display:inline-block; background-color:#005D5A; color:#ffffff; padding:12px 22px; text-decoration:none; border-radius:6px; font-weight:600;">Contact Support</a>
    @else
        <a href="{{ $cartUrl }}" style="display:inline-block; background-color:#CA5D27; color:#ffffff; padding:12px 22px; text-decoration:none; border-radius:6px; font-weight:600;">Complete Your Purchase</a>
    @endif
</p>

<p>Team Haneri</p>

<p>If you have any questions, reach us at
    <a href="mailto:{{ $supportEmail }}" style="color:#005D5A;">{{ $supportEmail }}</a>.
</p>
@endsection
