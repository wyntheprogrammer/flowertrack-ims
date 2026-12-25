// Use the page's existing refresh handler to update the DataTable and forecasts.
(() => {
    const progress = document.getElementById('trainingProgress');
    const button = document.getElementById('refreshDailyRecords');
    if (!progress || !button) return;

    const text = progress.querySelector('p');
    const label = button.querySelector('span');
    let running = false;
    let updatingForecasts = false;
    const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

    async function run(automatic = false) {
        if (running) return;
        running = true;
        button.disabled = true;
        let background = automatic;
        let job = window.showLoading('Training model...', automatic);
        let after = 0,
            trained = 0,
            failed = 0,
            insufficient = 0;
        const stale = document.querySelector('.prediction-table-container + [role="status"]');
        if (stale) stale.textContent = '';
        try {
            text.textContent =
                'Checking daily records including today’s movements and training changed stems. Keep this page open.';
            while (true) {
                const response = await fetch(progress.dataset.url, {
                    method: 'POST',
                    signal: AbortSignal.timeout(900000),
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': progress.dataset.token,
                    },
                    body: JSON.stringify({ after }),
                });
                if (response.redirected || [401, 403, 419].includes(response.status)) {
                    throw new Error('Reload the page and sign in again.');
                }
                if (!response.ok)
                    throw new Error('Could not update training. Retry with Refresh Daily Records.');
                const step = await response.json();
                if (step.busy) {
                    // Another worker owns the lock. Keep polling without blocking the page.
                    if (!background) {
                        window.hideLoading(job);
                        job = window.showLoading('Training model...', true);
                        background = true;
                    }
                    text.textContent = 'Another update is running. Waiting for it to finish…';
                    await wait(5000);
                    continue;
                }
                if (step.dailyPending) {
                    text.textContent = 'Completing earlier days before training…';
                    await wait(750);
                    continue;
                }
                trained += step.trained;
                failed += step.failed;
                insufficient += step.insufficient;
                if (!step.remaining) break;
                if (step.after <= after) throw new Error('Training paused. Refresh to retry.');
                after = step.after;
                text.textContent =
                    trained + ' trained · ' + step.remaining + ' pending. Keep this page open.';
            }
            text.textContent =
                failed || insufficient
                    ? trained +
                      ' trained · ' +
                      insufficient +
                      ' insufficient history · ' +
                      failed +
                      ' failed. Check the Laravel log for errors and refresh to retry.'
                    : trained
                      ? 'Training complete for ' + trained + ' stem(s).'
                      : 'No eligible stems need retraining.';
            updatingForecasts = true;
            button.disabled = false;
            label.textContent = 'Refresh Daily Records';
            button.dataset.automatic = String(automatic);
            button.click();
        } catch (error) {
            text.textContent = error.message + ' Saved predictions remain visible.';
        } finally {
            window.hideLoading(job);
            running = false;
            if (!updatingForecasts) {
                button.disabled = false;
                label.textContent = 'Refresh Daily Records';
            }
            updatingForecasts = false;
        }
    }

    button.addEventListener(
        'click',
        (event) => {
            if (updatingForecasts) return;
            event.stopImmediatePropagation();
            run();
        },
        true,
    );
    window.addEventListener(
        'load',
        () => {
            const notice = document.querySelector('.prediction-notice:not(#trainingProgress) p');
            if (notice)
                notice.textContent =
                    'Training includes today’s recorded movements. Today’s totals are provisional. Reopen this page or refresh after a change to update affected stems and forecasts.';
            run(true);
        },
        { once: true },
    );
})();
