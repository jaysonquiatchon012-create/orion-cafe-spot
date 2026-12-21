@extends('customer.layout')
@section('title','ORION CAFE SPOT | Your coffee, rewarded')
@section('content')
<section class="hero"><span class="eyebrow">YOUR COFFEE, A LITTLE MORE REWARDED</span><h1>Good coffee.<br><em>Good things follow.</em></h1><p>Collect stamps with every visit and enjoy a little something on us.</p><div class="home-actions"><a class="customer-button primary" href="{{ route('customer.register') }}">Start earning rewards <span>&gt;</span></a><a class="customer-button light" href="{{ route('customer.wifi') }}">Connect to WiFi <span>&gt;</span></a><a class="customer-button light" href="{{ route('customer.feedback') }}">Share feedback <span>&gt;</span></a></div><div class="reward-peek"><div><b>5 stamps</b><span>Free Upsize</span></div><i></i><div><b>10 stamps</b><span>Free Coffee</span></div></div></section>
<section class="welcome-note"><span class="eyebrow">MADE FOR YOUR DAILY RITUAL</span><h2>Your next favorite cup is waiting.</h2><p>Join the ORION loyalty club in a few taps. Your card is digital, personal, and always ready on your phone.</p></section>
@endsection
