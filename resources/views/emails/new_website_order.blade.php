@extends('emails.layout')

@section('documentTitle', 'New website order #' . $order->id)

@section('title', 'New website order')

@section('subtitle')
Order #{{ $order->id }} • {{ \Carbon\Carbon::parse($order->created_at)->format('d M Y, h:i A') }}
@endsection

@section('content')
<p style="margin-top:0;">A customer paid for an order on {{ $siteName }}.</p>

<div style="background-color:#f5f9f8; border-left:4px solid #005D5A; padding:15px; margin:20px 0;">
    <p style="margin:0 0 6px 0;"><strong>Customer:</strong> {{ $user->name }}</p>
    <p style="margin:0 0 6px 0;"><strong>Email:</strong> <a href="mailto:{{ $user->email }}" style="color:#005D5A;">{{ $user->email }}</a></p>
    @if(!empty($user->mobile))
        <p style="margin:0 0 6px 0;"><strong>Mobile:</strong> {{ $user->mobile }}</p>
    @endif
    <p style="margin:0 0 6px 0;"><strong>Payment:</strong> {{ $order->paymentStatusLabel() }}</p>
    <p style="margin:0;"><strong>Shipping address:</strong> {{ $order->shipping_address }}</p>
</div>

<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse; margin:10px 0 20px 0;">
    <thead>
    <tr>
        <th align="left" style="padding:12px; border-bottom:2px solid #005D5A; color:#005D5A;">Product</th>
        <th align="left" style="padding:12px; border-bottom:2px solid #005D5A; color:#005D5A;">Variant</th>
        <th align="center" style="padding:12px; border-bottom:2px solid #005D5A; color:#005D5A;">Qty</th>
        <th align="right" style="padding:12px; border-bottom:2px solid #005D5A; color:#005D5A;">Total</th>
    </tr>
    </thead>
    <tbody>
    @foreach ($items as $it)
        <tr>
            <td style="padding:10px; border-bottom:1px solid #e6e6e6;">{{ $it['name'] }}</td>
            <td style="padding:10px; border-bottom:1px solid #e6e6e6;">{{ $it['variant'] ?? '-' }}</td>
            <td style="padding:10px; border-bottom:1px solid #e6e6e6;" align="center">{{ $it['qty'] }}</td>
            <td style="padding:10px; border-bottom:1px solid #e6e6e6;" align="right">₹ {{ number_format((float) $it['total'], 2) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>

<p style="margin:0 0 22px 0; text-align:right;"><strong>Grand total:</strong> ₹ {{ number_format((float) $order->total_amount, 2) }}
    @if ($order->isPartCod())
        <br>Advance paid online: ₹ {{ number_format((float) $order->advance_amount, 2) }}
        <br><strong>Balance to collect on delivery:</strong> ₹ {{ number_format((float) $order->balance_amount, 2) }}
    @endif
</p>

<p style="margin:22px 0;">
    <a href="{{ $orderUrl }}"
       style="display:inline-block; background-color:#CA5D27; color:#ffffff; padding:12px 22px; text-decoration:none; border-radius:6px;">
        Open order in admin
    </a>
</p>

<p style="margin-top:28px; font-size:13px; color:#666;">Reply to this email to reach the customer.</p>
@endsection
