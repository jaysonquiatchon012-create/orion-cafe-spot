@extends('layout')
@section('title','Settings')
@section('content')
<div class="page-head"><div><span class="eyebrow">PREFERENCES</span><h1>Settings</h1><p>Business details and loyalty program rules.</p></div></div>
<section class="panel settings-panel"><span class="eyebrow">BUSINESS PROFILE</span><h2>ORION CAFE SPOT</h2><p class="muted">Digital Loyalty Card System</p><hr><span class="eyebrow">LOYALTY PROGRAM</span><div class="reward-card"><span class="reward-star">*</span><div><b>Free Upsize</b><small>Available at 5 stamps; does not deduct stamps</small></div></div><div class="reward-card"><span class="reward-star">+</span><div><b>Free Coffee</b><small>Available at 10 stamps; redemption starts a new cycle</small></div></div><hr><span class="eyebrow">SIGNED IN ACCOUNT</span><div class="person"><span class="avatar tint">{{ strtoupper(substr(auth()->user()->name,0,1)) }}</span><div><b>{{ auth()->user()->name }}</b><small>{{ auth()->user()->email }} · {{ ucfirst(auth()->user()->role) }}</small></div></div></section>
@endsection
