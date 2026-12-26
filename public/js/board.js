$(async function () {
    const user = await authGuard();
    if (!user) return;

    $('body').show();

    const BOARD_SIZE = 9;
    const WALL_GRID_SIZE = 8;
    const POLL_INTERVAL_MS = 1500;
    const GOAL_INFO = {
        R: { edge: 'bottom', label: 'Reach bottom row' },
        B: { edge: 'top', label: 'Reach top row' },
        G: { edge: 'right', label: 'Reach right column' },
        Y: { edge: 'left', label: 'Reach left column' }
    };

    const $board = $('#quoridor-board');
    const $boardWrapper = $('#board-wrapper');
    const $error = $('#board-error');
    const $resignBtn = $('#resign-btn');

    let currentGameId = null;
    let gameState = null;
    let actionMode = 'move';
    let hoverWall = null;
    let legalMoveSet = new Set();
    let legalWallSet = new Set();
    let lastRenderSignature = '';
    let pollTimer = null;
    let countdownTimer = null;
    let turnDeadlineMs = 0;
    let expiredRefreshSent = false;
    let isPolling = false;
    let isSubmitting = false;
    let stateSeq = 0;
    let resignConfirmTimer = null;
    let isConfirmingResign = false;

    const cellElements = [];

    function buildBoardGrid() {
        $board.empty();
        for (let y = 0; y < BOARD_SIZE; y++) {
            cellElements[y] = [];
            for (let x = 0; x < BOARD_SIZE; x++) {
                const $cell = $('<div>', {
                    class: 'board-cell',
                    'data-x': x,
                    'data-y': y,
                    role: 'gridcell'
                }).css({
                    gridColumn: x * 2 + 1,
                    gridRow: y * 2 + 1
                });
                $board.append($cell);
                cellElements[y][x] = $cell;
            }
        }
    }

    function getWallOrientation() {
        if (actionMode === 'wall-h') return 'H';
        if (actionMode === 'wall-v') return 'V';
        return null;
    }

    function canPlaceWallsNow() {
        if (!gameState || !gameState.is_my_turn || gameState.status !== 'active') {
            return false;
        }
        const me = gameState.players.find(p => p.pawn === gameState.my_pawn);
        return Boolean(me && me.walls_left > 0);
    }

    function setActionMode(nextMode) {
        if ((nextMode === 'wall-h' || nextMode === 'wall-v') && !canPlaceWallsNow()) {
            actionMode = 'move';
        } else {
            actionMode = nextMode;
        }

        $('.mode-btn').removeClass('active');
        $(`.mode-btn[data-mode="${actionMode}"]`).addClass('active');
        $board.toggleClass('wall-mode', actionMode !== 'move');

        if (actionMode === 'move') {
            hoverWall = null;
            clearWallPreview();
        } else {
            renderWallPreview();
        }
        renderWallAnchors();
    }

    function clearWallPreview() {
        $board.find('.wall-preview').remove();
    }

    function renderWallPreview() {
        clearWallPreview();
        const orientation = getWallOrientation();
        if (!orientation || !hoverWall || !canPlaceWallsNow()) {
            return;
        }

        const key = `${hoverWall.x},${hoverWall.y},${orientation}`;
        const isLegal = legalWallSet.has(key);
        const $preview = $('<div>', {
            class: `wall-preview ${isLegal ? 'valid' : 'invalid'}`
        });

        if (orientation === 'H') {
            $preview.css({
                gridRow: hoverWall.y * 2 + 2,
                gridColumn: `${hoverWall.x * 2 + 1} / span 3`
            });
        } else {
            $preview.css({
                gridColumn: hoverWall.x * 2 + 2,
                gridRow: `${hoverWall.y * 2 + 1} / span 3`
            });
        }

        $board.append($preview);
    }

    function renderWallAnchors() {
        $board.find('.wall-anchor-dot').remove();
        const orientation = getWallOrientation();
        if (!orientation || !canPlaceWallsNow()) {
            return;
        }

        for (let y = 0; y < WALL_GRID_SIZE; y++) {
            for (let x = 0; x < WALL_GRID_SIZE; x++) {
                if (!legalWallSet.has(`${x},${y},${orientation}`)) {
                    continue;
                }
                const $dot = $('<div>', { class: 'wall-anchor-dot' }).css({
                    gridColumn: x * 2 + 2,
                    gridRow: y * 2 + 2
                });
                $board.append($dot);
            }
        }
    }

    function computeWallSlotFromPointer(clientX, clientY) {
        const rect = $board[0].getBoundingClientRect();
        if (!rect.width || !rect.height) return null;

        const relX = Math.max(0, Math.min(rect.width - 1, clientX - rect.left));
        const relY = Math.max(0, Math.min(rect.height - 1, clientY - rect.top));

        const x = Math.min(WALL_GRID_SIZE - 1, Math.floor((relX / rect.width) * BOARD_SIZE));
        const y = Math.min(WALL_GRID_SIZE - 1, Math.floor((relY / rect.height) * BOARD_SIZE));
        return { x, y };
    }

    function getStateSignature(game) {
        return JSON.stringify({
            status: game.status,
            turn: game.current_turn_pawn,
            winner: game.winner_pawn,
            myPawn: game.my_pawn,
            myStatus: game.my_status,
            players: game.players.map(p => [p.pawn, p.x, p.y, p.walls_left, p.status, p.missed_turns]),
            walls: game.walls,
            legalMoves: game.legal_moves,
            legalWallsCount: game.legal_walls.length
        });
    }

    function updateCountdownDisplay() {
        const $timerText = $('#turn-timer-text');
        const $timerFill = $('#turn-timer-fill');

        if (!gameState || gameState.status !== 'active') {
            $timerText.text('--').removeClass('timer-low');
            $timerFill.css('width', '0%').removeClass('timer-low');
            return;
        }

        const duration = gameState.turn_duration_seconds || 30;
        const remainingMs = Math.max(0, turnDeadlineMs - Date.now());
        const secondsLeft = Math.ceil(remainingMs / 1000);
        const pct = Math.max(0, Math.min(100, (remainingMs / (duration * 1000)) * 100));
        const isLow = secondsLeft <= 8;

        $timerText.text(`${secondsLeft}s`).toggleClass('timer-low', isLow);
        $timerFill.css('width', `${pct}%`).toggleClass('timer-low', isLow);

        if (remainingMs <= 0 && !expiredRefreshSent && !isSubmitting) {
            expiredRefreshSent = true;
            fetchGameState(true);
        }
    }

    function renderBoardState(game) {
        gameState = game;
        currentGameId = game.id;

        const secondsLeft = typeof game.turn_seconds_left === 'number' ? game.turn_seconds_left : 0;
        turnDeadlineMs = Date.now() + secondsLeft * 1000;
        expiredRefreshSent = false;
        updateCountdownDisplay();

        const signature = getStateSignature(game);
        if (signature === lastRenderSignature) {
            return;
        }
        lastRenderSignature = signature;

        $('#room-code-badge').text(`Room ${game.room_code}`);

        const myGoal = GOAL_INFO[game.my_pawn];
        if (myGoal) {
            $boardWrapper.attr('data-goal-edge', myGoal.edge);
            const me = game.players.find(p => p.pawn === game.my_pawn);
            $('#goal-hint').text(
                me ? `${me.colour} Pawn • ${myGoal.label} • ${me.walls_left} walls left` : myGoal.label
            );
        } else {
            $boardWrapper.removeAttr('data-goal-edge');
            $('#goal-hint').text('');
        }

        const currentTurnPlayer = game.players.find(p => p.pawn === game.current_turn_pawn);
        $('#turn-bar').toggleClass('is-my-turn', Boolean(game.is_my_turn));
        const $turnDot = $('#turn-pawn-dot').attr('class', 'pawn-swatch');

        if (game.status === 'finished') {
            const winner = game.players.find(p => p.pawn === game.winner_pawn);
            if (winner) {
                $turnDot.addClass(`pawn-swatch-${winner.pawn.toLowerCase()}`);
                $('#turn-status-text').text(`Match Finished — ${winner.username} (${winner.colour}) wins`);
            } else {
                $('#turn-status-text').text('Match Finished');
            }
        } else if (currentTurnPlayer) {
            $turnDot.addClass(`pawn-swatch-${currentTurnPlayer.pawn.toLowerCase()}`);
            $('#turn-status-text').text(
                game.is_my_turn
                    ? `Your Turn (${currentTurnPlayer.colour})`
                    : `${currentTurnPlayer.username}'s Turn (${currentTurnPlayer.colour})`
            );
        } else {
            $('#turn-status-text').text('Match In Progress');
        }

        const $banner = $('#match-banner').removeClass('banner-victory banner-defeat');
        if (game.status === 'finished') {
            const winner = game.players.find(p => p.pawn === game.winner_pawn);
            const didWin = game.winner_pawn && game.winner_pawn === game.my_pawn;
            $banner.addClass(didWin ? 'banner-victory' : 'banner-defeat');
            $('#match-banner-text').text(
                didWin
                    ? 'Victory! You won the match.'
                    : (winner ? `${winner.username} (${winner.colour}) won the match.` : 'The match has ended.')
            );
            $banner.show();
        } else if (game.my_status === 'kicked') {
            $banner.addClass('banner-defeat');
            $('#match-banner-text').text('You are no longer active in this match. You can watch or return to lobbies.');
            $banner.show();
        } else {
            $banner.hide();
        }

        legalMoveSet = new Set(game.legal_moves.map(m => `${m.x},${m.y}`));
        legalWallSet = new Set(game.legal_walls.map(w => `${w.x},${w.y},${w.orientation}`));

        for (let y = 0; y < BOARD_SIZE; y++) {
            for (let x = 0; x < BOARD_SIZE; x++) {
                const $cell = cellElements[y][x];
                $cell.empty();
                $cell.toggleClass('legal-move', Boolean(game.is_my_turn) && legalMoveSet.has(`${x},${y}`));
            }
        }

        game.players.forEach(function (player) {
            if (player.status !== 'active') return;
            if (player.y < 0 || player.y >= BOARD_SIZE || player.x < 0 || player.x >= BOARD_SIZE) return;

            const isTurnPawn = game.status === 'active' && game.current_turn_pawn === player.pawn;
            const $pawn = $('<div>', {
                class: `pawn-piece pawn-piece-${player.pawn.toLowerCase()}` + (isTurnPawn ? ' active-turn-pawn' : '')
            }).text(player.pawn);
            cellElements[player.y][player.x].append($pawn);
        });

        $board.find('.placed-wall').remove();
        game.walls.forEach(function (wall) {
            const $wall = $('<div>', { class: 'placed-wall' });
            if (wall.orientation === 'H') {
                $wall.css({
                    gridRow: wall.y * 2 + 2,
                    gridColumn: `${wall.x * 2 + 1} / span 3`
                });
            } else {
                $wall.css({
                    gridColumn: wall.x * 2 + 2,
                    gridRow: `${wall.y * 2 + 1} / span 3`
                });
            }
            $board.append($wall);
        });

        const $playersList = $('#players-list').empty();
        game.players.forEach(function (player) {
            const isSelf = Number(player.user_id) === Number(user.id);
            const isTurn = game.status === 'active' && player.status === 'active' && game.current_turn_pawn === player.pawn;
            const isWinner = game.status === 'finished' && game.winner_pawn === player.pawn;
            const isKicked = player.status !== 'active';

            const $row = $('<li>', {
                class: 'player-row' + (isTurn ? ' is-turn' : '') + (isKicked ? ' is-kicked' : '')
            });

            const $nameEl = $('<span>', { class: 'player-name' }).text(
                isSelf ? `${player.username} (You)` : player.username
            );

            if (isWinner) {
                $nameEl.append($('<span>', { class: 'player-badge badge-winner' }).text('Winner'));
            } else if (isKicked) {
                $nameEl.append($('<span>', { class: 'player-badge badge-kicked' }).text('Out'));
            } else if (player.missed_turns > 0) {
                $nameEl.append(
                    $('<span>', { class: 'player-badge badge-warn' }).text(
                        `${player.missed_turns}/${game.max_missed_turns} AFK`
                    )
                );
            }

            const $subEl = $('<span>', { class: 'player-sub' }).text(player.colour);
            const $main = $('<div>', { class: 'player-main' }).append(
                $('<span>', {
                    class: `pawn-swatch pawn-swatch-${player.pawn.toLowerCase()}`,
                    'aria-hidden': 'true'
                }),
                $('<div>', { class: 'player-meta' }).append($nameEl, $subEl)
            );

            const $wallsBadge = $('<span>', { class: 'player-walls' }).text(
                isKicked ? '0 walls' : `${player.walls_left} wall${player.walls_left === 1 ? '' : 's'}`
            );

            $row.append($main, $wallsBadge);
            $playersList.append($row);
        });

        const canMove = game.status === 'active' && game.is_my_turn;
        const canWalls = canPlaceWallsNow();
        $('#mode-move-btn').prop('disabled', !canMove);
        $('#mode-wall-h-btn').prop('disabled', !canWalls);
        $('#mode-wall-v-btn').prop('disabled', !canWalls);

        if (!canMove || (!canWalls && actionMode !== 'move')) {
            setActionMode('move');
        } else {
            renderWallAnchors();
            renderWallPreview();
        }

        const canResign = game.status === 'active' && game.my_status === 'active';
        $resignBtn.prop('disabled', !canResign);
        if (!canResign) {
            resetResignConfirm();
        }

        if (game.status === 'finished') {
            stopPolling();
        }
    }

    function resetResignConfirm() {
        isConfirmingResign = false;
        if (resignConfirmTimer !== null) {
            clearTimeout(resignConfirmTimer);
            resignConfirmTimer = null;
        }
        $resignBtn.removeClass('confirming').text('Forfeit Match');
    }

    function stopPolling() {
        if (pollTimer !== null) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
        if (countdownTimer !== null) {
            clearInterval(countdownTimer);
            countdownTimer = null;
        }
    }

    function startPolling() {
        stopPolling();
        pollTimer = setInterval(function () {
            fetchGameState(true);
        }, POLL_INTERVAL_MS);
        countdownTimer = setInterval(updateCountdownDisplay, 250);
    }

    async function fetchGameState(silent = false) {
        if (silent && (isPolling || isSubmitting)) return;

        const reqSeq = ++stateSeq;
        isPolling = true;

        try {
            const url = currentGameId !== null
                ? `../api.php?__route=game/state&game_id=${encodeURIComponent(currentGameId)}`
                : '../api.php?__route=game/state';
            const response = await fetch(url, {
                method: 'GET',
                credentials: 'same-origin'
            });
            const data = await response.json();

            if (reqSeq !== stateSeq) return;

            if (response.status === 404 && currentGameId === null) {
                stopPolling();
                window.location.replace('lobbies.html');
                return;
            }

            if (!response.ok || !data.success || !data.game) {
                throw new Error(data.error || 'Failed to load game state.');
            }

            if (!silent) {
                $error.text('');
            }
            renderBoardState(data.game);
        } catch (err) {
            if (reqSeq !== stateSeq) return;
            if (!silent) {
                $error.text(err.message || 'Failed to load game state.');
            }
        } finally {
            if (reqSeq === stateSeq) {
                isPolling = false;
            }
        }
    }

    async function submitGameAction(route, payload) {
        if (isSubmitting || !gameState) return;

        isSubmitting = true;
        $error.text('');
        const body = Object.assign({ game_id: currentGameId }, payload);

        let shouldRefresh = false;

        try {
            const response = await fetch(`../api.php?__route=${route}`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(body)
            });
            const data = await response.json();

            if (!response.ok || !data.success || !data.game) {
                throw new Error(data.error || 'Action failed.');
            }

            stateSeq++;
            hoverWall = null;
            clearWallPreview();
            renderBoardState(data.game);
        } catch (err) {
            $error.text(err.message || 'Action failed.');
            shouldRefresh = true;
        } finally {
            isSubmitting = false;
        }

        if (shouldRefresh) {
            await fetchGameState(true);
        }
    }

    $('.mode-btn').on('click', function () {
        if ($(this).prop('disabled')) return;
        setActionMode($(this).data('mode'));
    });

    $board.on('click', '.board-cell', function () {
        if (actionMode !== 'move' || isSubmitting || !gameState || !gameState.is_my_turn) {
            return;
        }

        const x = Number($(this).data('x'));
        const y = Number($(this).data('y'));
        if (!legalMoveSet.has(`${x},${y}`)) {
            return;
        }

        submitGameAction('game/move', { x, y });
    });

    $board.on('mousemove', function (event) {
        if (actionMode === 'move' || !canPlaceWallsNow()) {
            return;
        }

        const slot = computeWallSlotFromPointer(event.clientX, event.clientY);
        if (!slot) return;

        if (!hoverWall || hoverWall.x !== slot.x || hoverWall.y !== slot.y) {
            hoverWall = slot;
            renderWallPreview();
        }
    });

    $board.on('mouseleave', function () {
        hoverWall = null;
        clearWallPreview();
    });

    $board.on('click', function (event) {
        const orientation = getWallOrientation();
        if (!orientation || isSubmitting || !canPlaceWallsNow()) {
            return;
        }

        const slot = computeWallSlotFromPointer(event.clientX, event.clientY);
        if (!slot) return;

        if (!legalWallSet.has(`${slot.x},${slot.y},${orientation}`)) {
            $error.text('Cannot place a wall there.');
            return;
        }

        submitGameAction('game/wall', {
            x: slot.x,
            y: slot.y,
            orientation
        });
    });

    $board.on('contextmenu', function (event) {
        if (actionMode === 'move' || !canPlaceWallsNow()) {
            return;
        }
        event.preventDefault();
        setActionMode(actionMode === 'wall-h' ? 'wall-v' : 'wall-h');
    });

    $(document).on('keydown', function (event) {
        if (event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }
        if (!gameState || gameState.status !== 'active' || !gameState.is_my_turn) {
            return;
        }
        const key = event.key.toLowerCase();
        if (key === 'm' || key === 'escape') {
            setActionMode('move');
        } else if (key === 'h' && canPlaceWallsNow()) {
            setActionMode('wall-h');
        } else if (key === 'v' && canPlaceWallsNow()) {
            setActionMode('wall-v');
        } else if (key === 'r' && canPlaceWallsNow()) {
            setActionMode(actionMode === 'wall-h' ? 'wall-v' : 'wall-h');
        }
    });

    $resignBtn.on('click', function () {
        if ($(this).prop('disabled') || isSubmitting) return;

        if (!isConfirmingResign) {
            isConfirmingResign = true;
            $resignBtn.addClass('confirming').text('Click Again to Confirm Forfeit');
            resignConfirmTimer = setTimeout(resetResignConfirm, 4000);
            return;
        }

        resetResignConfirm();
        submitGameAction('game/resign', {});
    });

    $(window).on('beforeunload', stopPolling);

    buildBoardGrid();
    await fetchGameState(false);
    if (gameState && gameState.status !== 'finished') {
        startPolling();
    }
});
