(function () {
    const config = window.orionConfig;
    if (!config) return;

    const $ = (selector) => document.querySelector(selector);
    const modal = $('#customer-modal');
    const status = $('#scan-status');
    const placeholder = $('.reader-placeholder');
    const toggleButton = $('#toggle-scanner');
    const retryButton = $('#retry-scanner');
    let scanner = null;
    let scanning = false;
    let starting = false;
    let readingCustomer = false;
    let transactionBusy = false;
    let current = null;
    let wantedScanning = true;
    let cameraFailed = false;
    let pageHidden = false;
    let retryKey = null;
    let retryAction = null;
    let seenAt = 0;

    function toast(message) {
        const element = $('#toast');
        element.textContent = message;
        element.classList.add('show');
        setTimeout(() => element.classList.remove('show'), 2600);
    }

    function uuid() {
        if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
            const r = crypto.getRandomValues(new Uint8Array(1))[0] & 15;
            return (c === 'x' ? r : (r & 3) | 8).toString(16);
        });
    }

    function updateScannerControls() {
        toggleButton.textContent = scanning ? 'Stop scanner' : 'Start scanner';
        toggleButton.disabled = starting;
        toggleButton.hidden = cameraFailed && !scanning;
        retryButton.hidden = scanning || starting || !cameraFailed;
    }

    async function stopScanner() {
        if (!scanner || !scanning) {
            scanning = false;
            updateScannerControls();
            return;
        }
        try {
            await scanner.stop();
        } catch (error) {
            // The stream may already have stopped during navigation.
        }
        scanning = false;
        updateScannerControls();
    }

    async function startScanner() {
        if (scanning || starting || pageHidden || !modal.hidden) return;
        wantedScanning = true;
        cameraFailed = false;
        retryButton.hidden = true;
        status.textContent = 'Requesting camera access...';
        starting = true;
        updateScannerControls();
        try {
            if (!window.Html5Qrcode) throw new Error('Scanner library could not load. Check your connection and retry.');
            scanner = scanner || new Html5Qrcode('reader');
            await scanner.start(
                { facingMode: 'environment' },
                { fps: 10, qrbox: { width: 240, height: 240 } },
                onRead,
                () => {}
            );
            scanning = true;
            if (pageHidden || !modal.hidden) {
                await stopScanner();
                return;
            }
            if (placeholder) placeholder.hidden = true;
            status.textContent = 'Camera is on. Point it at a customer QR code.';
        } catch (error) {
            const denied = /NotAllowed|Permission|denied|permission/i.test(String(error?.name || error?.message || error));
            status.textContent = denied
                ? 'Camera access was denied. Enable Camera for this HTTPS site in browser settings, then retry.'
                : (error?.message || 'Camera unavailable. Check camera access, then retry.');
            retryButton.hidden = false;
            wantedScanning = false;
            cameraFailed = true;
        } finally {
            starting = false;
            updateScannerControls();
        }
    }

    function renderCustomer() {
        if (!current) return;
        $('#card-name').textContent = current.name;
        $('#card-code').textContent = current.code;
        $('#card-count').textContent = current.stamps;
        $('#card-dots').innerHTML = Array.from({ length: 10 }, (_, index) =>
            `<i class="${index < current.stamps ? 'filled' : ''}" aria-label="Stamp ${index + 1} ${index < current.stamps ? 'collected' : 'empty'}"></i>`
        ).join('');
        const rewards = [
            ['Free Upsize', current.upsize, current.redeemed.includes('Free Upsize'), 5],
            ['Free Coffee', current.coffee, current.redeemed.includes('Free Coffee'), 10]
        ];
        $('#card-rewards').innerHTML = rewards.map(([name, available, redeemed, threshold]) =>
            available
                ? `<button type="button" class="badge reward redeem-button" data-reward="${name}">Redeem ${name}</button>`
                : `<span class="badge collecting">${redeemed ? `${name} redeemed` : `${name} at ${threshold} stamps`}</span>`
        ).join('');
        $('#add-stamp').textContent = 'ADD STAMP (+)';
        $('#add-stamp').disabled = transactionBusy || current.pendingStamp || current.status !== 'active' || current.stamps >= 10;
        $('#void-stamp').disabled = transactionBusy || current.pendingStamp || current.status !== 'active' || current.stamps <= 0;
        $('#finish-action').disabled = transactionBusy;
    }

    async function onRead(text) {
        if (readingCustomer || Date.now() - seenAt < 1200 || !modal.hidden) return;
        readingCustomer = true;
        seenAt = Date.now();
        let token = text.trim();
        try {
            const url = new URL(token, location.origin);
            if (url.pathname.includes('/c/') || url.pathname.includes('/scan/')) {
                token = url.pathname.split('/').filter(Boolean).pop();
            }
        } catch (error) {}
        try {
            const response = await fetch(`${config.scanBase}/${encodeURIComponent(token)}`, {
                headers: { Accept: 'application/json' }
            });
            if (!response.ok) throw new Error('This QR code is not linked to an active customer.');
            current = await response.json();
            renderCustomer();
            await stopScanner();
            modal.hidden = false;
            $('#action-feedback').textContent = 'Choose Add Stamp (+) or Void Stamp (-).';
            $('#modal-error').textContent = '';
        } catch (error) {
            toast(error?.message || 'Unable to read this customer QR code.');
        } finally {
            readingCustomer = false;
        }
    }

    async function transact(action) {
        if (transactionBusy || !current) return;
        if ((action === 'add' && current.stamps >= 10) || (action === 'void' && current.stamps <= 0)) return;
        const key = retryAction === action && retryKey ? retryKey : uuid();
        retryAction = action;
        retryKey = key;
        transactionBusy = true;
        $('#modal-error').textContent = '';
        $('#action-feedback').textContent = action === 'add' ? 'Adding one stamp...' : 'Voiding one stamp...';
        $('#add-stamp').textContent = action === 'add' ? 'ADDING...' : 'ADD STAMP (+)';
        $('#void-stamp').textContent = action === 'void' ? 'VOIDING...' : 'VOID STAMP (-)';
        renderCustomer();
        try {
            const response = await fetch(`${config.stampBase}/${current.id}/stamp`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': config.csrf
                },
                body: JSON.stringify({ action, idempotency_key: key })
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.message || 'The stamp transaction failed. Please retry.');
            current = data.customer;
            retryKey = null;
            retryAction = null;
            renderCustomer();
            $('#action-feedback').textContent = data.message;
            toast(data.message);
        } catch (error) {
            $('#modal-error').textContent = error?.message || 'The stamp transaction failed. Please retry.';
            $('#action-feedback').textContent = 'Balance unchanged until the server confirms a transaction.';
        } finally {
            transactionBusy = false;
            $('#add-stamp').textContent = 'ADD STAMP (+)';
            $('#void-stamp').textContent = 'VOID STAMP (-)';
            renderCustomer();
        }
    }

    async function prepareStamp() {
        if (transactionBusy || !current || current.pendingStamp || current.stamps >= 10 || current.status !== 'active') return;
        transactionBusy = true;
        $('#modal-error').textContent = '';
        $('#action-feedback').textContent = 'Preparing a stamp for confirmation...';
        renderCustomer();
        try {
            const response = await fetch(config.stampBase + '/' + current.id + '/stamp/pending', {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': config.csrf }
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.message || 'Could not prepare this stamp.');
            current.pendingStamp = true;
            current.pendingConfirmationToken = data.confirmation_token;
            $('#action-feedback').textContent = 'Stamp pending. Click Done – Another Scan to confirm and save it, or close this card to cancel.';
        } catch (error) {
            $('#modal-error').textContent = error?.message || 'Could not prepare this stamp.';
            $('#action-feedback').textContent = 'No stamp has been saved.';
        } finally {
            transactionBusy = false;
            renderCustomer();
        }
    }

    async function redeem(event) {
        const reward = event.target.dataset.reward;
        if (!reward || transactionBusy) return;
        const customerName = current?.name || 'this customer';
        if (!window.confirm(`Confirm redeeming ${reward} for ${customerName}?`)) return;
        transactionBusy = true;
        renderCustomer();
        try {
            const response = await fetch(`${config.stampBase}/${current.id}/redeem`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': config.csrf },
                body: JSON.stringify({ reward })
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.message || 'Redemption failed.');
            current = data.customer;
            renderCustomer();
            $('#action-feedback').textContent = data.message;
            toast(data.message);
        } catch (error) {
            $('#modal-error').textContent = error.message;
        } finally {
            transactionBusy = false;
            renderCustomer();
        }
    }

    async function finishAction() {
        if (transactionBusy || !current) return;
        if (!current.pendingStamp) {
            closeCustomer();
            return;
        }

        transactionBusy = true;
        $('#modal-error').textContent = '';
        $('#action-feedback').textContent = 'Confirming and saving the pending stamp...';
        renderCustomer();
        try {
            const response = await fetch(config.stampBase + '/' + current.id + '/stamp/confirm', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': config.csrf },
                body: JSON.stringify({ confirmation_token: current.pendingConfirmationToken })
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.message || 'Stamp confirmation failed.');
            current = data.customer;
            transactionBusy = false;
            toast(data.message);
            closeCustomer();
        } catch (error) {
            $('#modal-error').textContent = error?.message || 'Stamp confirmation failed.';
            $('#action-feedback').textContent = 'The pending stamp was not confirmed. You can retry or close this card to cancel.';
        } finally {
            transactionBusy = false;
            if (!modal.hidden) renderCustomer();
        }
    }

    function discardPendingStamp(keepalive = false) {
        if (!current?.pendingStamp) return;
        const customerId = current.id;
        current.pendingStamp = false;
        current.pendingConfirmationToken = null;
        fetch(config.stampBase + '/' + customerId + '/stamp/cancel', {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': config.csrf },
            keepalive
        }).catch(() => {});
    }

    function closeCustomer() {
        if (transactionBusy) return;
        discardPendingStamp();
        modal.hidden = true;
        current = null;
        $('#modal-error').textContent = '';
        if (wantedScanning) startScanner();
    }

    $('#add-stamp').addEventListener('click', prepareStamp);
    $('#void-stamp').addEventListener('click', () => transact('void'));
    $('#card-rewards').addEventListener('click', redeem);
    $('#finish-action').addEventListener('click', finishAction);
    $('#close-card').addEventListener('click', closeCustomer);
    modal.addEventListener('click', (event) => {
        if (event.target === modal) closeCustomer();
    });
    toggleButton.addEventListener('click', async () => {
        if (scanning) {
            wantedScanning = false;
            await stopScanner();
            status.textContent = 'Scanner is stopped.';
            updateScannerControls();
        } else {
            wantedScanning = true;
            await startScanner();
        }
    });
    retryButton.addEventListener('click', startScanner);
    window.addEventListener('pagehide', () => { pageHidden = true; discardPendingStamp(true); stopScanner(); });
    window.addEventListener('pageshow', () => {
        pageHidden = false;
        if (wantedScanning && modal.hidden && !scanning) startScanner();
    });

    startScanner();
})();
