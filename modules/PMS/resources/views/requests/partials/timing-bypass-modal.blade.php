{{-- Timing bypass modal for Dial-A early completion override --}}
<div class="admin-password-overlay" id="timingBypassModal" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="timingBypassTitle">
    <div class="admin-password-modal" style="max-width: 440px; padding: 24px 22px 20px;">
        {{-- Step 1: Warning prompt with Continue bypass --}}
        <div id="timingBypassStepPrompt">
            <h2 id="timingBypassTitle">Notice</h2>
            <p id="timingBypassMessage"></p>
            <div class="admin-password-actions">
                <button class="button button-light" type="button" id="timingBypassPromptCancel">Cancel</button>
                <button class="button button-primary" type="button" id="timingBypassPromptContinue">Continue</button>
            </div>
        </div>

        {{-- Step 2: IT Administrator password input --}}
        <div id="timingBypassStepPassword" style="display:none;">
            <h2>IT Administrator Authorization</h2>
            <p>Enter the password of the IT Administrator's account to bypass this condition.</p>

            <div id="timingBypassError" class="alert alert-error" style="display:none; color:#b91c1c; background:#fef2f2; border:1px solid #fecaca; margin-bottom:14px; font-size:12px; padding:10px 12px; border-radius:6px;"></div>

            <div class="form-field">
                <label for="timingBypassPasswordInput">Administrator password</label>
                <input id="timingBypassPasswordInput" type="password" autocomplete="current-password" placeholder="Enter IT Administrator password" required>
            </div>
            <div class="admin-password-actions">
                <button class="button button-light" type="button" id="timingBypassPasswordCancel">Cancel</button>
                <button class="button button-primary" type="button" id="timingBypassPasswordConfirm">Confirm</button>
            </div>
        </div>
    </div>
</div>
