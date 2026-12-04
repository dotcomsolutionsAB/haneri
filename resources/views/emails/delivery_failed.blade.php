@extends('emails.layout')

@section('documentTitle', 'Delivery Attempt Failed - Order #' . $order->id)

@section('title', 'Delivery Attempt Failed')

@section('subtitle')
Order #{{ $order->id }}
@endsection

@section('content')
<h2 style="color:#005D5A; margin-top:0;">Hello {{ $user->name }},</h2>
<p>Our courier partner was unable to deliver your order.</p>

<div style="background-color:#dff2f0; border-left:4px solid #005D5A; padding:15px; margin:20px 0;">
    <p style="margin:0 0 6px 0;"><strong>Order ID:</strong> #{{ $order->id }}</p>
    <p style="margin:0 0 6px 0;"><strong>Courier Partner:</strong> {{ $courier }}</p>
    <p style="margin:0;"><strong>Reason:</strong> {{ $reason }}</p>
</div>

<p>Please track your shipment or contact our support team for assistance.</p>

<p style="margin:24px 0;">
    <a href="{{ $frontendUrl }}/account/orders/{{ $order->id }}"
       style="display:inline-block; background-color:#CA5D27; color:#ffffff; text-decoration:none; padding:10px 20px; border-radius:6px; font-weight:600;">
        Track Your Order
    </a>
</p>

<p>If you have any questions, reach us at
    <a href="mailto:{{ $supportEmail }}" style="color:#005D5A;">{{ $supportEmail }}</a>.
</p>
@endsection
