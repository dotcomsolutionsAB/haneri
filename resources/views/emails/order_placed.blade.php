@extends('emails.layout')

@section('documentTitle', 'Order #' . $order->id . ' - ' . $siteName)

@section('title', 'Your Haneri order is confirmed!')

@section('subtitle')
Order #{{ $order->id }} • {{ \Carbon\Carbon::parse($order->created_at)->format('d M Y, h:i A') }}
@endsection

@section('content')
<h2 style="color:#005D5A; margin-top:0;">Hello {{ $user->name }},</h2>
<p>Thank you for choosing Haneri! Your order has been successfully confirmed.</p>
<p>We will notify you once your order is ready for dispatch.</p>

<div style="background-color:#dff2f0; border-left:4px solid #005D5A; padding:15px; margin:20px 0;">
    <p style="margin:0 0 6px 0;"><strong>Status:</strong> {{ ucfirst($order->status) }}</p>
    <p style="margin:0 0 6px 0;"><strong>Payment:</strong> {{ $order->paymentStatusLabel() }}</p>
    <p style="margin:0;"><strong>Shipping Address:</strong> {{ $order->shipping_address }}</p>
</div>

<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse; margin:10px 0 20px 0;">
    <thead>
    <tr>
        <th align="left" style="padding:12px; border-bottom:2px solid #005D5A; color:#005D5A;">Product</th>
        <th align="left" style="padding:12px; border-bottom:2px solid #005D5A; color:#005D5A;">Variant</th>
        <th align="center" style="padding:12px; border-bottom:2px solid #005D5A; color:#005D5A;">Qty</th>
        <th align="right" style="padding:12px; border-bottom:2px solid #005D5A; color:#005D5A;">Price</th>
        <th align="right" style="padding:12px; border-bottom:2px solid #005D5A; color:#005D5A;">Total</th>
    </tr>
    </thead>
    <tbody>
    @foreach ($items as $it)
        <tr>
            <td style="padding:10px; border-bottom:1px solid #e6e6e6;">{{ $it['name'] }}</td>
            <td style="padding:10px; border-bottom:1px solid #e6e6e6;">{{ $it['variant'] ?? '-' }}</td>
            <td style="padding:10px; border-bottom:1px solid #e6e6e6;" align="center">{{ $it['qty'] }}</td>
            <td style="padding:10px; border-bottom:1px solid #e6e6e6;" align="right">₹ {{ number_format((float)$it['price'], 2) }}</td>
            <td style="padding:10px; border-bottom:1px solid #e6e6e6;" align="right">₹ {{ number_format((float)$it['total'], 2) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>

<table width="100%" cellpadding="0" cellspacing="0" style="margin-top:10px;">
    <tr>
        <td align="right" style="padding:6px 0;"><strong>Grand Total:</strong></td>
        <td align="right" style="padding:6px 0; width:140px;">₹ {{ number_format((float)$order->total_amount, 2) }}</td>
    </tr>
    @if ($order->isPartCod())
    <tr>
        <td align="right" style="padding:6px 0;">Paid online:</td>
        <td align="right" style="padding:6px 0;">₹ {{ number_format((float)$order->advance_amount, 2) }}</td>
    </tr>
    <tr>
        <td align="right" style="padding:6px 0;"><strong>Pay on delivery:</strong></td>
        <td align="right" style="padding:6px 0;"><strong>₹ {{ number_format((float)$order->balance_amount, 2) }}</strong></td>
    </tr>
    @endif
</table>

<p style="margin:22px 0;">
    <a href="{{ $orderUrl }}"
       style="display:inline-block; background-color:#CA5D27; color:#ffffff; padding:12px 22px; text-decoration:none; border-radius:6px;">
        View Order
    </a>
</p>

<p>If you have any questions, reach us at
    <a href="mailto:{{ $supportEmail }}" style="color:#005D5A;">{{ $supportEmail }}</a>.
    For technical issues, contact
    <a href="mailto:{{ $techSupportEmail }}" style="color:#005D5A;">{{ $techSupportEmail }}</a>.
</p>
@endsection
