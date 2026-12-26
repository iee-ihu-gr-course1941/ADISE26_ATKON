$(function () {
    const messages = {
        configuration: 'School sign-in is not configured yet.',
        denied: 'School sign-in was cancelled.',
        failed: 'School sign-in failed. Please try again.',
        state: 'The sign-in request expired or could not be verified. Please try again.'
    };
    const failureStages = {
        configuration: 'School sign-in could not load its server configuration.',
        token: 'The school authorization code could not be exchanged for a token.',
        profile: 'The school token was accepted, but the profile could not be loaded.',
        identity: 'The school profile did not contain a supported student identity.',
        database: 'The student was verified, but the game account could not be loaded or created.',
        session: 'The student was verified, but the game session could not be started.',
        callback: 'School sign-in failed while processing the callback.'
    };
    const error = new URLSearchParams(window.location.search).get('auth_error');
    if (error) {
        const stage = new URLSearchParams(window.location.search).get('auth_stage');
        $('#auth-error').text(
            error === 'failed' ? failureStages[stage] || messages.failed : messages[error] || messages.failed
        );
        window.history.replaceState({}, document.title, window.location.pathname);
    }

    $('.tab-btn').on('click', function () {
        $('.tab-btn').removeClass('active');
        $(this).addClass('active');
        $('#auth-error').text('');
        $('.auth-form').hide();
        $($(this).data('target')).show();
    });

    fetch('api.php?__route=users/me', { method: 'GET', credentials: 'same-origin' })
        .then(res => res.ok ? res.json() : null)
        .then(data => {
            if (data && data.success && data.user) {
                window.location.replace('html/lobbies.html');
            }
        })
        .catch(() => {});

    $('#login-form').on('submit', async function (event) {
        event.preventDefault();
        const $button = $(this).find('button[type="submit"]').prop('disabled', true);
        $('#auth-error').text('');

        try {
            const response = await fetch('api.php?__route=auth/login', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({
                    username: $('#login-username').val().trim(),
                    password: $('#login-password').val()
                })
            });
            const data = await response.json();
            if (!response.ok || !data.success) {
                $('#auth-error').text(data.error || 'Login failed.');
                return;
            }

            window.location.replace('html/lobbies.html');
        } catch {
            $('#auth-error').text('Network error. Please try again.');
        } finally {
            $button.prop('disabled', false);
        }
    });

    $('#register-form').on('submit', async function (event) {
        event.preventDefault();
        const $button = $(this).find('button[type="submit"]').prop('disabled', true);
        $('#auth-error').text('');

        try {
            const response = await fetch('api.php?__route=auth/register', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({
                    username: $('#register-username').val().trim(),
                    password: $('#register-password').val()
                })
            });
            const data = await response.json();
            if (!response.ok || !data.success) {
                $('#auth-error').text(data.error || 'Registration failed.');
                return;
            }

            window.location.replace('html/lobbies.html');
        } catch {
            $('#auth-error').text('Network error. Please try again.');
        } finally {
            $button.prop('disabled', false);
        }
    });
});