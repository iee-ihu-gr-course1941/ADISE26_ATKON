$(async function () {
    const user = await authGuard();
    if (!user) return;

    $('body').show();

    const BOARD_SIZE = 9;
    const WALL_GRID_SIZE = 8;
    const POLL_INTERVAL_MS = 1500;
    const COL_LABELS = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I'];

    const $board = $('#quoridor-board');
    const $boardWrapper = $('#board-wrapper');
    const $error = $('#board-error');
    const $resignBtn = $('#resign-btn');
    const $victoryModal = $('#victory-modal');
    const $rulesModal = $('#rules-modal');
    const $soundToggleBtn = $('#sound-toggle-btn');

    let currentGameId = null;
    let gameState = null;
    let actionMode = 'move';
    let hoverWall = null;
    let legalMoveViewMap = new Map();
    let legalWallViewMap = new Map();
    let lastRenderSignature = '';
    let prevPositions = new Map();
    let prevWallCount = null;
    let prevStatus = null;
    let prevWasMyTurn = null;
    let lastMoveInfo = null;
    let hasShownGameOverModal = false;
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

    function worldCellToView(x, y, perspectivePawn) {
        switch (perspectivePawn) {
            case 'R':
                return { x: BOARD_SIZE - 1 - x, y: BOARD_SIZE - 1 - y };
            case 'G':
                return { x: y, y: BOARD_SIZE - 1 - x };
            case 'Y':
                return { x: BOARD_SIZE - 1 - y, y: x };
            default:
                return { x, y };
        }
    }

    function worldWallToView(x, y, orientation, perspectivePawn) {
        const flipOri = orientation === 'H' ? 'V' : 'H';
        switch (perspectivePawn) {
            case 'R':
                return { x: WALL_GRID_SIZE - 1 - x, y: WALL_GRID_SIZE - 1 - y, orientation };
            case 'G':
                return { x: y, y: WALL_GRID_SIZE - 1 - x, orientation: flipOri };
            case 'Y':
                return { x: WALL_GRID_SIZE - 1 - y, y: x, orientation: flipOri };
            default:
                return { x, y, orientation };
        }
    }

    function buildCoordinateRails() {
        const $colsTop = $('#board-cols-top').empty();
        const $rowsLeft = $('#board-rows-left').empty();

        for (let i = 0; i < BOARD_SIZE; i++) {
            $('<span>', { class: 'coord-label' })
                .css('gridColumn', i * 2 + 1)
                .text(COL_LABELS[i])
                .appendTo($colsTop);

            $('<span>', { class: 'coord-label' })
                .css('gridRow', i * 2 + 1)
                .text(BOARD_SIZE - i)
                .appendTo($rowsLeft);
        }
    }

    function buildBoardGrid() {
        buildCoordinateRails();
        $board.empty();
        for (let vy = 0; vy < BOARD_SIZE; vy++) {
            cellElements[vy] = [];
            for (let vx = 0; vx < BOARD_SIZE; vx++) {
                const classes = ['board-cell'];
                if ((vx + vy) % 2 === 1) {
                    classes.push('cell-alt');
                }
                if (vy === 0) {
                    classes.push('goal-row-cell');
                }
                const $cell = $('<div>', {
                    class: classes.join(' '),
                    'data-vx': vx,
                    'data-vy': vy,
                    role: 'gridcell'
                }).css({
                    gridColumn: vx * 2 + 1,
                    gridRow: vy * 2 + 1
                });
                $board.append($cell);
                cellElements[vy][vx] = $cell;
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
        const isLegal = legalWallViewMap.has(key);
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

        for (let vy = 0; vy < WALL_GRID_SIZE; vy++) {
            for (let vx = 0; vx < WALL_GRID_SIZE; vx++) {
                if (!legalWallViewMap.has(`${vx},${vy},${orientation}`)) {
                    continue;
                }
                const $dot = $('<div>', { class: 'wall-anchor-dot' }).css({
                    gridColumn: vx * 2 + 2,
                    gridRow: vy * 2 + 2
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
            isPractice: game.is_practice,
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

    function populateVictorySparks(show) {
        const $sparks = $('#victory-sparks').empty();
        if (!show) return;

        const positions = [12, 24, 38, 52, 66, 78, 88, 30, 60, 74];
        positions.forEach(function (leftPct, idx) {
            $('<span>', { class: 'spark' })
                .css({
                    left: `${leftPct}%`,
                    bottom: `${10 + (idx % 4) * 14}%`,
                    animationDelay: `${(idx * 0.24).toFixed(2)}s`
                })
                .appendTo($sparks);
        });
    }

    function openVictoryModal(game) {
        const winner = game.players.find(p => p.pawn === game.winner_pawn);
        const me = game.players.find(p => p.pawn === game.my_pawn);
        const didWin = Boolean(game.winner_pawn && game.winner_pawn === game.my_pawn);

        const $card = $('#victory-card').removeClass('is-victory is-defeat');
        if (didWin) {
            $card.addClass('is-victory');
            $('#victory-title').text('Victory!');
            $('#victory-subtitle').text('You conquered the labyrinth and won the match.');
        } else if (winner) {
            $card.addClass('is-defeat');
            $('#victory-title').text('Defeat');
            $('#victory-subtitle').text(`${winner.username} (${winner.colour}) won the match.`);
        } else {
            $('#victory-title').text('Match Finished');
            $('#victory-subtitle').text('The match has ended.');
        }

        $('#victory-mode').text(game.max_players === 4 ? '4P FFA' : '1v1');
        $('#victory-walls-placed').text(game.walls.length);
        $('#victory-my-walls').text(me ? me.walls_left : 0);

        populateVictorySparks(didWin);
        $victoryModal.addClass('is-open');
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

        const perspectivePawn = game.my_pawn || 'B';
        const isInitialRender = prevWallCount === null;
        const wallAdded = !isInitialRender && game.walls.length > prevWallCount;
        let movedPawnThisUpdate = null;

        if (prevPositions.size > 0) {
            game.players.forEach(function (player) {
                if (player.status !== 'active') return;
                const previous = prevPositions.get(player.pawn);
                if (previous && (previous.x !== player.x || previous.y !== player.y)) {
                    movedPawnThisUpdate = { pawn: player.pawn, x: player.x, y: player.y };
                }
            });
        }

        if (wallAdded) {
            lastMoveInfo = null;
        } else if (movedPawnThisUpdate) {
            lastMoveInfo = movedPawnThisUpdate;
        }

        if (!isInitialRender && window.QuoridorSound) {
            if (game.status === 'finished' && prevStatus === 'active') {
                if (game.winner_pawn && game.winner_pawn === game.my_pawn) {
                    window.QuoridorSound.playVictory();
                } else {
                    window.QuoridorSound.playDefeat();
                }
            } else if (wallAdded) {
                window.QuoridorSound.playWall();
            } else if (movedPawnThisUpdate) {
                window.QuoridorSound.playMove();
            }

            if (game.status === 'active' && game.is_my_turn && prevWasMyTurn === false) {
                setTimeout(function () {
                    if (window.QuoridorSound) {
                        window.QuoridorSound.playYourTurn();
                    }
                }, 140);
            }
        }

        const nextPositions = new Map();
        game.players.forEach(function (player) {
            if (player.status === 'active') {
                nextPositions.set(player.pawn, { x: player.x, y: player.y });
            }
        });
        prevPositions = nextPositions;
        prevWallCount = game.walls.length;
        prevStatus = game.status;
        prevWasMyTurn = Boolean(game.is_my_turn);

        $('#room-code-badge').text(`Room ${game.room_code}`);
        $('#practice-match-note').toggle(Boolean(game.is_practice));

        if (game.my_pawn) {
            $boardWrapper.attr('data-my-pawn', game.my_pawn.toLowerCase());
            const me = game.players.find(p => p.pawn === game.my_pawn);
            $('#goal-hint').text(
                me ? `${me.colour} Pawn • Reach top row • ${me.walls_left} walls left` : 'Reach top row'
            );
        } else {
            $boardWrapper.removeAttr('data-my-pawn');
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
            $('#open-summary-btn').show();
            $banner.show();
        } else if (game.my_status === 'kicked') {
            $banner.addClass('banner-defeat');
            $('#match-banner-text').text('You are no longer active in this match. You can watch or return to lobbies.');
            $('#open-summary-btn').hide();
            $banner.show();
        } else {
            $('#open-summary-btn').hide();
            $banner.hide();
        }

        legalMoveViewMap = new Map();
        game.legal_moves.forEach(function (move) {
            const viewPos = worldCellToView(move.x, move.y, perspectivePawn);
            legalMoveViewMap.set(`${viewPos.x},${viewPos.y}`, { x: move.x, y: move.y });
        });

        legalWallViewMap = new Map();
        game.legal_walls.forEach(function (wall) {
            const viewWall = worldWallToView(wall.x, wall.y, wall.orientation, perspectivePawn);
            legalWallViewMap.set(`${viewWall.x},${viewWall.y},${viewWall.orientation}`, {
                x: wall.x,
                y: wall.y,
                orientation: wall.orientation
            });
        });

        const lastMoveView = lastMoveInfo
            ? worldCellToView(lastMoveInfo.x, lastMoveInfo.y, perspectivePawn)
            : null;

        for (let vy = 0; vy < BOARD_SIZE; vy++) {
            for (let vx = 0; vx < BOARD_SIZE; vx++) {
                const $cell = cellElements[vy][vx];
                $cell.empty();
                $cell.toggleClass('legal-move', Boolean(game.is_my_turn) && legalMoveViewMap.has(`${vx},${vy}`));
                $cell.toggleClass(
                    'cell-last-move',
                    Boolean(lastMoveView && lastMoveView.x === vx && lastMoveView.y === vy)
                );
            }
        }

        game.players.forEach(function (player) {
            if (player.status !== 'active') return;
            if (player.y < 0 || player.y >= BOARD_SIZE || player.x < 0 || player.x >= BOARD_SIZE) return;

            const viewPos = worldCellToView(player.x, player.y, perspectivePawn);
            const isTurnPawn = game.status === 'active' && game.current_turn_pawn === player.pawn;
            const justMoved = Boolean(movedPawnThisUpdate && movedPawnThisUpdate.pawn === player.pawn);
            const classes = [`pawn-piece`, `pawn-piece-${player.pawn.toLowerCase()}`];
            if (isTurnPawn) classes.push('active-turn-pawn');
            if (justMoved) classes.push('pawn-just-moved');

            const $pawn = $('<div>', { class: classes.join(' ') }).text(player.pawn);
            cellElements[viewPos.y][viewPos.x].append($pawn);
        });

        $board.find('.placed-wall').remove();
        const totalWallsPlaced = game.walls.length;
        game.walls.forEach(function (wall, index) {
            const viewWall = worldWallToView(wall.x, wall.y, wall.orientation, perspectivePawn);
            const isLatestWall = index === totalWallsPlaced - 1 && !lastMoveInfo;
            const classes = ['placed-wall'];
            if (isLatestWall) classes.push('wall-latest');
            if (wallAdded && index === totalWallsPlaced - 1) classes.push('wall-just-placed');

            const $wall = $('<div>', { class: classes.join(' ') });
            if (viewWall.orientation === 'H') {
                $wall.css({
                    gridRow: viewWall.y * 2 + 2,
                    gridColumn: `${viewWall.x * 2 + 1} / span 3`
                });
            } else {
                $wall.css({
                    gridColumn: viewWall.x * 2 + 2,
                    gridRow: `${viewWall.y * 2 + 1} / span 3`
                });
            }
            $board.append($wall);
        });

        const totalPlayerWalls = game.max_players === 4 ? 5 : 10;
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

            const wallsLeft = isKicked ? 0 : player.walls_left;
            const $wallsCount = $('<span>', { class: 'player-walls-count' }).text(
                `${wallsLeft}/${totalPlayerWalls}`
            );
            const $top = $('<div>', { class: 'player-row-top' }).append($main, $wallsCount);

            const $rack = $('<div>', { class: 'wall-rack', 'aria-hidden': 'true' });
            for (let i = 0; i < totalPlayerWalls; i++) {
                $('<span>', {
                    class: `wall-pip ${i < wallsLeft ? 'available' : 'used'}`
                }).appendTo($rack);
            }

            $row.append($top, $rack);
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
            if (!hasShownGameOverModal) {
                hasShownGameOverModal = true;
                openVictoryModal(game);
            }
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

        const vx = Number($(this).data('vx'));
        const vy = Number($(this).data('vy'));
        const worldMove = legalMoveViewMap.get(`${vx},${vy}`);
        if (!worldMove) {
            return;
        }

        submitGameAction('game/move', { x: worldMove.x, y: worldMove.y });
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

        const worldWall = legalWallViewMap.get(`${slot.x},${slot.y},${orientation}`);
        if (!worldWall) {
            $error.text('Cannot place a wall there.');
            return;
        }

        submitGameAction('game/wall', {
            x: worldWall.x,
            y: worldWall.y,
            orientation: worldWall.orientation
        });
    });

    $board.on('contextmenu', function (event) {
        if (actionMode === 'move' || !canPlaceWallsNow()) {
            return;
        }
        event.preventDefault();
        setActionMode(actionMode === 'wall-h' ? 'wall-v' : 'wall-h');
    });

    function syncSoundToggleUi() {
        const isMuted = window.QuoridorSound ? window.QuoridorSound.isMuted() : true;
        $soundToggleBtn
            .toggleClass('is-muted', isMuted)
            .attr('aria-pressed', isMuted ? 'true' : 'false');
        $('#sound-toggle-label').text(isMuted ? 'Muted' : 'Sound');
    }

    $soundToggleBtn.on('click', function () {
        if (!window.QuoridorSound) return;
        window.QuoridorSound.toggleMute();
        syncSoundToggleUi();
    });

    $('#rules-btn').on('click', function () {
        $rulesModal.addClass('is-open');
    });

    $('#rules-close-btn, #rules-ok-btn').on('click', function () {
        $rulesModal.removeClass('is-open');
    });

    $rulesModal.on('click', function (event) {
        if (event.target === this) {
            $rulesModal.removeClass('is-open');
        }
    });

    $('#inspect-board-btn').on('click', function () {
        $victoryModal.removeClass('is-open');
    });

    $('#open-summary-btn').on('click', function () {
        if (gameState && gameState.status === 'finished') {
            openVictoryModal(gameState);
        }
    });

    $victoryModal.on('click', function (event) {
        if (event.target === this) {
            $victoryModal.removeClass('is-open');
        }
    });

    $(document).on('keydown', function (event) {
        if (event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }
        const key = event.key.toLowerCase();
        if (key === 'escape' && $rulesModal.hasClass('is-open')) {
            $rulesModal.removeClass('is-open');
            return;
        }
        if (key === 'escape' && $victoryModal.hasClass('is-open')) {
            $victoryModal.removeClass('is-open');
            return;
        }
        if (!gameState || gameState.status !== 'active' || !gameState.is_my_turn) {
            return;
        }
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

    syncSoundToggleUi();
    buildBoardGrid();
    await fetchGameState(false);
    if (gameState && gameState.status !== 'finished') {
        startPolling();
    }
});
