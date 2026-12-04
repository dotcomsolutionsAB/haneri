@extends('emails.layout')

@section('documentTitle', 'Order Cancelled - Order #' . $order->id)

@section('title', 'Order Cancelled')

@section('subtitle')
Order #{{ $order->id }}
@endsection

@section('content')
<h2 style="color:#005D5A; margin-top:0;">Hello {{ $user->name }},</h2>
<p>Your Haneri order <strong>#{{ $order->id }}</strong> has been cancelled.</p>

<div style="background-color:#dff2f0; border-left:4px solid #005D5A; padding:15px; margin:20px 0;">
    <p style="margin:0 0 6px 0;"><strong>Order:</strong> #{{ $order->id }}</p>
    <p style="margin:0 0 6px 0;"><strong>Amount:</strong> ₹{{ number_format((float) $order->total_amount, 2) }}</p>
    <p style="margin:0;"><strong>Status:</strong> Cancelled</p>
</div>

<p>{{ $note }}</p>

<p style="margin:24px 0;">
    <a href="{{ $frontendUrl }}/account/orders/{{ $order->id }}"
       style="display:inline-block; background-color:#CA5D27; color:#ffffff; text-decoration:none; padding:10px 20px; border-radius:6px; font-weight:600;">
        View Order
    </a>
</p>

<p>If you have any questions, reach us at
    <a href="mailto:{{ $supportEmail }}" style="color:#005D5A;">{{ $supportEmail }}</a>.
</p>
@endsection
