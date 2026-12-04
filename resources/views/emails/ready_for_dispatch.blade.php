@extends('emails.layout')

@section('documentTitle', 'Ready for Dispatch - Order #' . $order->id)

@section('title', 'Your order is ready for dispatch')

@section('subtitle')
Order #{{ $order->id }}
@endsection

@section('content')
<h2 style="color:#005D5A; margin-top:0;">Hello {{ $user->name }},</h2>
<p>Your order is ready and awaiting collection by our courier partner.</p>

<div style="background-color:#dff2f0; border-left:4px solid #005D5A; padding:15px; margin:20px 0;">
    <p style="margin:0 0 6px 0;"><strong>Order ID:</strong> #{{ $order->id }}</p>
    <p style="margin:0 0 6px 0;"><strong>Courier Partner:</strong> {{ $courier }}</p>
    @foreach ($awbs as $row)
        <p style="margin:0;"><strong>AWB Number:</strong> {{ $row['awb'] }}</p>
    @endforeach
</div>

<p>Tracking updates will become available once the courier processes your shipment.</p>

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
