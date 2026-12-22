@extends('layout')

@section('title', 'Customer profile')

@push('head')
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js" integrity="sha512-CNgIRecGo7nphbeZ04Sc13ka07paqdeTu0WR1IM4kNcpmBAUSHSQX0FslNhTDadL4O5SAGapGt4FodqL8My0mA==" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
@endpush

@section('content')
    @php
        $currentCycleRedemptions = $customer->redemptions->where('cycle_number', $customer->cycle_number);
        $upsizeRedeemed = $currentCycleRedemptions->contains('reward_name', 'Free Upsize');
        $coffeeRedeemed = $currentCycleRedemptions->contains('reward_name', 'Free Coffee');
        $upsizeState = $upsizeRedeemed ? 'Redeemed' : ($customer->active_stamps >= 5 ? 'Eligible' : 'In progress');
        $coffeeState = $coffeeRedeemed ? 'Redeemed' : ($customer->active_stamps >= 10 ? 'Eligible' : 'In progress');
    @endphp

    <div class="admin-customer-profile">
        <a class="back-link profile-back" href="{{ route('customers') }}"><span aria-hidden="true">&larr;</span> Back to customers</a>

        <header class="profile-heading">
            <div class="profile-heading-copy">
                <span class="eyebrow">CUSTOMER PROFILE</span>
                <h1>{{ $customer->full_name }}</h1>
                <div class="profile-identifiers">
                    <span><b>Customer ID</b> <code>{{ $customer->customer_code }}</code></span>
                    <span><b>Joined</b> {{ $customer->created_at->format('M j, Y') }}</span>
                </div>
            </div>
            <span class="badge {{ $customer->account_status === 'active' ? 'collecting' : 'inactive' }} profile-account-status">
                {{ ucfirst($customer->account_status) }}
            </span>
        </header>

        <div class="profile-grid">
            <section class="panel balance-card profile-balance-card" aria-labelledby="current-balance-heading">
                <span class="eyebrow" id="current-balance-heading">CURRENT STAMP BALANCE</span>
                <div class="balance">{{ $customer->active_stamps }}<small> / 10 stamps</small></div>
                <div class="dots large profile-stamp-dots" aria-label="{{ $customer->active_stamps }} of 10 stamps">
                    @for ($stamp = 1; $stamp <= 10; $stamp++)
                        <i class="{{ $stamp <= $customer->active_stamps ? 'filled' : '' }}" aria-hidden="true"></i>
                    @endfor
                </div>
                <div class="profile-card-meta">
                    <span>Cycle {{ $customer->cycle_number }}</span>
                    <span>Permanent loyalty card</span>
                </div>

                <div class="profile-qr-section">
                    <span class="profile-qr-label">CUSTOMER QR CODE</span>
                    @if ($customer->qr_secret)
                        <div id="customer-qr" class="customer-qr" aria-label="Customer QR code"></div>
                        <span class="profile-card-identifier">{{ $customer->customer_code }}</span>
                    @else
                        <p class="profile-qr-unavailable">QR code is unavailable for this account.</p>
                    @endif
                </div>
            </section>

            <section class="panel profile-rewards-panel" aria-labelledby="reward-status-heading">
                <div class="section-head profile-section-head">
                    <div>
                        <h2 id="reward-status-heading">Reward status</h2>
                        <p>Earned rewards stay available until redeemed.</p>
                    </div>
                </div>

                <div class="profile-reward-item">
                    <span class="profile-reward-count" aria-hidden="true">5</span>
                    <div class="profile-reward-copy">
                        <b>Free Upsize</b>
                        <small>Unlocked at 5 stamps. Does not reset your balance.</small>
                    </div>
                    <span class="badge profile-reward-status {{ $upsizeState === 'Redeemed' ? 'redeemed' : ($upsizeState === 'Eligible' ? 'reward' : 'collecting') }}">{{ $upsizeState }}</span>
                </div>

                <div class="profile-reward-item">
                    <span class="profile-reward-count" aria-hidden="true">10</span>
                    <div class="profile-reward-copy">
                        <b>Free Coffee</b>
                        <small>Unlocked at 10 stamps. Redemption starts a new cycle.</small>
                    </div>
                    <span class="badge profile-reward-status {{ $coffeeState === 'Redeemed' ? 'redeemed' : ($coffeeState === 'Eligible' ? 'reward' : 'collecting') }}">{{ $coffeeState }}</span>
                </div>

                <p class="profile-reward-note">Reward redemption is completed by staff in the QR scanner.</p>
            </section>
        </div>

        <section class="panel recent profile-history-panel" aria-labelledby="stamp-history-heading">
            <div class="section-head">
                <div>
                    <h2 id="stamp-history-heading">Stamp history</h2>
                    <p>All recorded stamp changes and reward redemptions.</p>
                </div>
            </div>
            <div class="table-wrap profile-history-wrap">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">ACTION</th>
                            <th scope="col">BALANCE CHANGE</th>
                            <th scope="col">STAFF MEMBER</th>
                            <th scope="col">REASON</th>
                            <th scope="col">DATE</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($history as $entry)
                            <tr>
                                <td>{{ $entry['action'] }}</td>
                                <td>{{ $entry['balance'] }}</td>
                                <td>{{ $entry['staff'] }}</td>
                                <td>{{ $entry['reason'] }}</td>
                                <td>{{ $entry['created_at']->format('M j, Y g:i A') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="empty">No stamp transactions or reward redemptions have been recorded.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection

@push('scripts')
    @if ($customer->qr_secret)
        <script nonce="{{ request()->attributes->get('csp_nonce') }}">
            const customerQrTarget = document.getElementById('customer-qr');
            if (window.QRCode && customerQrTarget) {
                new QRCode(customerQrTarget, {
                    text: @json($customer->qr_secret),
                    width: 136,
                    height: 136,
                    colorDark: '#292724',
                    colorLight: '#ffffff',
                    correctLevel: QRCode.CorrectLevel.M
                });
            } else if (customerQrTarget) {
                customerQrTarget.textContent = 'QR code unavailable. Refresh this page.';
            }
        </script>
    @endif
@endpush
