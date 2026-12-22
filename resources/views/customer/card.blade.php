@extends('customer.layout')
@section('title','My ORION loyalty card')
@push('head')<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js" integrity="sha512-CNgIRecGo7nphbeZ04Sc13ka07paqdeTu0WR1IM4kNcpmBAUSHSQX0FslNhTDadL4O5SAGapGt4FodqL8My0mA==" crossorigin="anonymous" referrerpolicy="no-referrer"></script>@endpush
@section('content')
<section class="card-page">
    <div class="card-heading"><span class="eyebrow">ORION CAFE SPOT LOYALTY CLUB</span><h1>Your loyalty card</h1><p>Collect one stamp for every drink. Show your personal QR code at the counter.</p></div>
    @php
        $upsizeRedeemed = $customer->redemptions->contains('reward_name', 'Free Upsize');
        $upsizeAvailable = $customer->active_stamps >= 5 && !$upsizeRedeemed;
        $coffeeAvailable = $customer->active_stamps >= 10;
    @endphp
    <article class="loyalty-card">
        <header class="card-brand"><span class="mini-mark" aria-hidden="true">O</span><b>ORION CAFE SPOT<small>LOYALTY CLUB</small></b><span class="active-pill">{{ strtoupper($customer->account_status) }} MEMBER</span></header>
        <div class="card-content-grid">
            <section class="card-member" aria-label="Member information and QR code">
                <div class="member-field"><span>MEMBER NAME</span><strong class="member-name">{{ $customer->first_name }} {{ $customer->last_name }}</strong></div>
                <div class="member-field"><span>MEMBER ID</span><strong class="member-code">{{ $customer->customer_code }}</strong></div>
                <div class="card-qr"><div id="loyalty-qr" role="img" aria-label="Your permanent personal loyalty QR code"></div></div>
            </section>
            <section class="card-progress" aria-label="Current loyalty card">
                <div class="stamp-heading"><span>CURRENT CARD</span><strong><span id="stamp-count">{{ $customer->active_stamps }}</span><small>/10</small></strong></div>
                <div class="customer-stamps" aria-label="Ten stamp slots">@for($i=1;$i<=10;$i++)
                    @php $isFive = $i===5; $isTen = $i===10; $earned = $i<=$customer->active_stamps; @endphp
                    <span class="stamp-dot {{ $earned?'earned':'' }} {{ $isFive?'reward-five':'' }} {{ $isTen?'reward-ten':'' }} {{ $isFive&&$upsizeAvailable?'available':'' }} {{ $isFive&&$upsizeRedeemed?'redeemed':'' }} {{ $isTen&&$coffeeAvailable?'available':'' }}" @if($isFive)title="Free Upsize" aria-label="5th stamp reward: Free Upsize"@elseif($isTen)title="Free Coffee" aria-label="10th stamp reward: Free Coffee"@else aria-label="Stamp {{ $i }} {{ $earned?'collected':'empty' }}"@endif>@if($isFive)<span>Free Upsize</span>@elseif($isTen)<span>Free Coffee</span>@elseif($earned)<span aria-hidden="true">+</span>@endif</span>
                @endfor</div>
                <div class="card-reward-status"><span><b>Free Upsize</b><small id="upsize-state">{{ $upsizeAvailable?'Available':($upsizeRedeemed?'Redeemed':'Locked') }}</small></span><span><b>Free Coffee</b><small id="coffee-state">{{ $coffeeAvailable?'Available':'Locked' }}</small></span></div>
                <div class="card-stat"><span>Current cycle</span><b id="cycle-count">{{ $customer->cycle_number }}</b></div>
            </section>
        </div>
        <footer class="card-instruction">PLEASE SHOW THIS QR TO OUR TEAM AT THE COUNTER.</footer>
    </article>
    <section class="wallet-panel card-wallet" aria-label="Google Wallet"><span class="eyebrow">KEEP YOUR LOYALTY CARD HANDY</span>@if($walletConfigured)<a class="customer-button wallet full" href="{{ route('customer.wallet',$accessToken) }}"><span class="wallet-g">G</span> Add to Google Wallet</a>@else<button type="button" class="customer-button wallet-disabled full" disabled>Add to Google Wallet</button>@endif</section>
</section>
@endsection
@push('scripts')<script nonce="{{ request()->attributes->get('csp_nonce') }}">
const upsizeUnlocked = @json($upsizeAvailable), upsizeWasRedeemed = @json($upsizeRedeemed);
function paintStampSlots(stamps, upsizeAvailable, upsizeRedeemed, coffeeAvailable){
    document.querySelectorAll('.customer-stamps .stamp-dot').forEach((slot,index)=>{
        const n=index+1, earned=n<=stamps, five=n===5, ten=n===10, label=slot.querySelector('span');
        slot.classList.toggle('earned',earned);slot.classList.toggle('available',(five&&upsizeAvailable)||(ten&&coffeeAvailable));slot.classList.toggle('redeemed',five&&upsizeRedeemed);
        slot.setAttribute('aria-label',five?'5th stamp reward: Free Upsize':ten?'10th stamp reward: Free Coffee':`Stamp ${n} ${earned?'collected':'empty'}`);
        if(label&&five)label.textContent='Free Upsize';else if(label&&ten)label.textContent='Free Coffee';else if(earned)slot.textContent='+';else slot.textContent='';
    });
}
if(window.QRCode){new QRCode(document.getElementById('loyalty-qr'),{text:@json($customer->qr_secret),width:168,height:168,colorDark:'#292724',colorLight:'#ffffff',correctLevel:QRCode.CorrectLevel.M});}else{document.getElementById('loyalty-qr').textContent='QR unavailable. Refresh this page.';}
setInterval(async()=>{try{const r=await fetch(@json(route('customer.card.status',$accessToken)),{cache:'no-store',headers:{Accept:'application/json'}});if(!r.ok)return;const d=await r.json();document.getElementById('stamp-count').textContent=d.stamps;document.getElementById('cycle-count').textContent=d.cycle;paintStampSlots(d.stamps,d.upsize,d.upsize_redeemed,d.coffee);document.getElementById('upsize-state').textContent=d.upsize?'Available':(d.upsize_redeemed?'Redeemed':'Locked');document.getElementById('coffee-state').textContent=d.coffee?'Available':'Locked';}catch(e){}},20000);
</script>@endpush
