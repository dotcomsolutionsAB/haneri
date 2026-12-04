@extends('emails.layout')

@section('documentTitle', 'Welcome to ' . $siteName)

@section('title')
Welcome to {{ $siteName }}
@endsection

@section('content')
<h2 style="color: #005D5A;">Hello {{ $user->name }},</h2>
<p>Thank you for registering with us! Your account has been successfully created.</p>

<div style="background-color: #dff2f0; border-left: 4px solid #005D5A; padding: 15px; margin: 20px 0;">
    <h3 style="margin: 0 0 10px 0; color: #005D5A;">Account Details:</h3>
    <p style="margin: 5px 0;"><strong>Email:</strong> {{ $user->email }}</p>
    <p style="margin-top: 10px;"><em>You can now log in and start exploring.</em></p>
</div>

<p style="margin-bottom: 30px;">
    <a href="{{ $loginUrl }}" style="display: inline-block; background-color: #005D5A; color: #ffffff; padding: 12px 25px; text-decoration: none; border-radius: 6px;">
        Go to Login
    </a>
</p>

<p>If you didn’t create this account, please ignore this email or contact our support team:</p>
<ul style="list-style:none; padding-left:0; color:#005D5A; margin:0 0 20px 0;">
    <li>📩 <strong>Customer Support:</strong>
        <a href="mailto:{{ $supportEmail }}" style="color:#005D5A;">{{ $supportEmail }}</a>
    </li>
    <li>🛠 <strong>Technical Support:</strong>
        <a href="mailto:{{ $techSupportEmail }}" style="color:#005D5A;">{{ $techSupportEmail }}</a>
    </li>
</ul>
@endsection
