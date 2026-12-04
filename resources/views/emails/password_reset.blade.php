@extends('emails.layout')

@section('documentTitle', 'Welcome to ' . $siteName)

@section('title', 'Password Reset Request')

@section('content')
<h2 style="color: #005D5A; margin-top: 0;">Hello {{ $user->name ?? 'User' }},</h2>
<p>Your password has been reset. Please use the temporary password below to log in.</p>

<div style="background-color: #dff2f0; border-left: 4px solid #005D5A; padding: 15px; margin: 20px 0;">
    <p style="margin:0 0 8px 0; color:#005D5A; font-weight:bold;">Temporary Password</p>
    <div style="font-size:20px; font-weight:bold; margin:10px 0 0 0; letter-spacing:1px;">
        {{ $newPassword }}
    </div>
</div>

<p style="margin: 20px 0 10px;">
    <a href="{{ $loginUrl }}" style="display:inline-block; background-color:#CA5D27; color:#ffffff; padding:12px 24px; text-decoration:none; border-radius:6px;">
        Go to Login
    </a>
</p>

<p style="margin-top: 15px;"><strong>Important:</strong> For your security, please log in and <strong>change this password immediately</strong>.</p>

<p style="margin-top: 25px;">If you didn’t request this change, please contact our support team:</p>
<ul style="list-style:none; padding-left:0; color:#005D5A; margin:0 0 20px 0;">
    <li>📩 <strong>Customer Support:</strong> <a href="mailto:{{ $supportEmail }}" style="color:#005D5A;">{{ $supportEmail }}</a></li>
    <li>🛠 <strong>Technical Support:</strong> <a href="mailto:{{ $techSupportEmail }}" style="color:#005D5A;">{{ $techSupportEmail }}</a></li>
</ul>
@endsection
