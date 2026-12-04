@extends('emails.layout')

@section('documentTitle', 'Refund Processed - Order #' . $order->id)

@section('title', 'Refund Processed')

@section('subtitle')
Order #{{ $order->id }}
@endsection

@section('content')
<h2 style="color:#005D5A; margin-top:0;">Hello {{ $user->name }},</h2>
<p>Your refund has been successfully processed.</p>

<div style="background-color:#dff2f0; border-left:4px solid #005D5A; padding:15px; margin:20px 0;">
    <p style="margin:0 0 6px 0;"><strong>Order ID:</strong> #{{ $order->id }}</p>
    <p style="margin:0 0 6px 0;"><strong>Refund Amount:</strong> ₹{{ number_format((float) $refundAmount, 2) }}</p>
    @if ($refundReference)
        <p style="margin:0;"><strong>Refund Reference:</strong> {{ $refundReference }}</p>
    @endif
</div>

<p>The amount will reflect in your account as per your payment provider's processing timeline.</p>

<p style="margin:24px 0;">
    <a href="{{ $frontendUrl }}/account/orders/{{ $order->id }}"
       style="display:inline-block; background-color:#CA5D27; color:#ffffff; text-decoration:none; padding:10px 20px; border-radius:6px; font-weight:600;">
        View Order
    </a>
</p>

<p>Team Haneri</p>

<p>If you have any questions, reach us at
    <a href="mailto:{{ $supportEmail }}" style="color:#005D5A;">{{ $supportEmail }}</a>.
</p>
@endsection
