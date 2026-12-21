@extends('customer.layout')
@section('title','Welcome to ORION CAFE SPOT')
@section('content')
<section class="welcome-card"><div class="welcome-mark">O</div><span class="eyebrow">YOU ARE IN</span><h1>Welcome, {{ $customer->first_name }}!</h1><p>Your rewards journey starts here. Your personal card is ready whenever you are.</p><a class="customer-button primary full" href="{{ route('customer.card',$accessToken) }}">Get your loyalty card <span>&gt;</span></a><p class="save-hint">Save the next page as a bookmark. This private link is your card access; there is no password or automatic recovery.</p></section>
@endsection
