<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
    .fi-body:has(.bp-dashboard-page),
    .fi-body:has(.bp-dashboard-page) .fi-main-ctn,
    .fi-body:has(.bp-dashboard-page) .fi-main {
        background-color: #f3f0e6;
    }

    .fi-body:has(.bp-dashboard-page) .fi-main-ctn {
        background-image:
            radial-gradient(ellipse 55% 36% at 0% -8%, rgba(255, 101, 0, 0.20), transparent 60%),
            radial-gradient(ellipse 28% 22% at 100% 0%, rgba(11, 114, 128, 0.06), transparent 55%);
        background-repeat: no-repeat;
        min-height: calc(100dvh - 4rem);
    }

    .fi-body:has(.bp-dashboard-page) .fi-main {
        max-width: none !important;
        background-color: transparent;
    }

    html.dark .fi-body:has(.bp-dashboard-page),
    html.dark .fi-body:has(.bp-dashboard-page) .fi-main-ctn,
    html.dark .fi-body:has(.bp-dashboard-page) .fi-main {
        background-color: #10110f;
    }

    html.dark .fi-body:has(.bp-dashboard-page) .fi-main-ctn {
        background-image:
            radial-gradient(ellipse 55% 36% at 0% -8%, rgba(255, 101, 0, 0.12), transparent 60%),
            radial-gradient(ellipse 28% 22% at 100% 0%, rgba(94, 231, 245, 0.08), transparent 55%);
    }

    .bp-dashboard-page .fi-page-header-main-ctn,
    .bp-dashboard-page .fi-page-main,
    .bp-dashboard-page .fi-page-content {
        gap: 0;
    }

    .bp-dash {
        --bp-ink: #161410;
        --bp-muted: #5c564c;
        --bp-dim: #8a8276;
        --bp-card: #fffcf7;
        --bp-card-2: #f7f4ec;
        --bp-line: rgba(22, 20, 16, 0.12);
        --bp-divider: rgba(22, 20, 16, 0.1);
        --bp-accent: #FF6500;
        --bp-accent-2: #161410;
        --bp-cyan: #0b7280;
        --bp-ok: #157a3a;
        --bp-warn: #b45309;
        --bp-bad: #dc2626;
        --bp-kicker: #0b7280;
        --bp-canvas: #f3f0e6;
        --bp-mark: #161410;
        --bp-hero-rule: #FF6500;
        --bp-focus: #161410;
        --bp-link: #0b7280;
        --bp-ticket-bg: #fffdf8;
        --bp-ticket-ink: #161410;
        --bp-ticket-shadow: #FF6500;
        --bp-ticket-border: 1px solid rgba(22, 20, 16, 0.1);
        --bp-ticket-perf: transparent;
        --bp-open: #157a3a;
        --bp-closed: #9a3412;
        --bp-cta-bg: #FF6500;
        --bp-cta-ink: #161410;
        --bp-cta-border: transparent;
        --bp-cta-shadow: none;
        --bp-cta-shadow-hover: none;
        --bp-stat-shadow: 0 1px 2px rgba(22, 20, 16, 0.04), 0 10px 28px rgba(22, 20, 16, 0.05);
        --bp-stat-shadow-hover: 0 1px 2px rgba(22, 20, 16, 0.05), 0 14px 32px rgba(22, 20, 16, 0.07);
        --bp-panel-bg: #fffcf7;
        --bp-panel-border: 1px solid rgba(22, 20, 16, 0.1);
        --bp-panel-shadow: 0 1px 2px rgba(22, 20, 16, 0.04), 0 12px 32px rgba(22, 20, 16, 0.05);
        --bp-bar: #161410;
        --bp-bar-empty: #e6e1d4;
        --bp-bar-today: #FF6500;
        --bp-bar-shadow: none;
        --bp-bar-today-shadow: none;
        --bp-bar-today-outline: 0 solid transparent;
        --bp-today-label: #161410;
        --bp-mix-track: #efeae0;
        --bp-mix-border: 1px solid rgba(22, 20, 16, 0.12);
        --bp-pay-card: #161410;
        --bp-row-bg: #f7f4ec;
        --bp-row-hover: #161410;
        --bp-promo-bg: #fffdf8;
        --bp-promo-border: 1.5px dashed rgba(22, 20, 16, 0.28);
        --bp-chip-bg: #fffcf7;
        --bp-chip-border: 1.5px solid rgba(22, 20, 16, 0.18);
        --bp-value-pink: #161410;
        --bp-value-cyan: #161410;
        color: var(--bp-ink);
        font-family: "Plus Jakarta Sans", "Avenir Next", ui-sans-serif, system-ui, sans-serif;
        display: flex;
        flex-direction: column;
        gap: 1.15rem;
        padding: 0.35rem 0 2.5rem;
    }

    html.dark .bp-dash {
        --bp-ink: #f4f1e8;
        --bp-muted: #b7b2a8;
        --bp-dim: #8a857c;
        --bp-card: #1a1b18;
        --bp-card-2: #22231f;
        --bp-line: rgba(244, 241, 232, 0.12);
        --bp-divider: rgba(244, 241, 232, 0.1);
        --bp-accent: #FF6500;
        --bp-accent-2: #f4f1e8;
        --bp-cyan: #5ee7f5;
        --bp-ok: #4ade80;
        --bp-warn: #fbbf24;
        --bp-bad: #f87171;
        --bp-kicker: #5ee7f5;
        --bp-canvas: #10110f;
        --bp-mark: #f4f1e8;
        --bp-hero-rule: #FF6500;
        --bp-focus: #FF6500;
        --bp-link: #5ee7f5;
        --bp-ticket-bg: #1a1b18;
        --bp-ticket-ink: #f4f1e8;
        --bp-ticket-shadow: none;
        --bp-ticket-border: 1px solid rgba(244, 241, 232, 0.1);
        --bp-ticket-perf: transparent;
        --bp-open: #4ade80;
        --bp-closed: #fb923c;
        --bp-cta-bg: #FF6500;
        --bp-cta-ink: #161410;
        --bp-cta-border: transparent;
        --bp-cta-shadow: none;
        --bp-cta-shadow-hover: none;
        --bp-stat-shadow: none;
        --bp-stat-shadow-hover: none;
        --bp-panel-bg: #1a1b18;
        --bp-panel-border: 1px solid rgba(244, 241, 232, 0.1);
        --bp-panel-shadow: none;
        --bp-bar: #d9d4c8;
        --bp-bar-empty: #2a2b27;
        --bp-bar-today: #FF6500;
        --bp-bar-shadow: none;
        --bp-bar-today-shadow: none;
        --bp-bar-today-outline: 0 solid transparent;
        --bp-today-label: #FF6500;
        --bp-mix-track: #2a2b27;
        --bp-mix-border: 0 solid transparent;
        --bp-pay-card: #e7e2d4;
        --bp-row-bg: #151613;
        --bp-row-hover: rgba(255, 232, 21, 0.45);
        --bp-promo-bg: #151613;
        --bp-promo-border: 1px dashed rgba(255, 232, 21, 0.35);
        --bp-chip-bg: #151613;
        --bp-chip-border: 1px solid rgba(244, 241, 232, 0.14);
        --bp-value-pink: #f4f1e8;
        --bp-value-cyan: #f4f1e8;
    }

    .bp-dash a { color: inherit; text-decoration: none; }
    .bp-dash a:focus-visible {
        outline: 2px solid var(--bp-focus);
        outline-offset: 3px;
    }

    .bp-kicker {
        margin: 0;
        font-size: 0.7rem;
        font-weight: 700;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        color: var(--bp-kicker);
    }

    .bp-hero {
        display: grid;
        grid-template-columns: minmax(0, 1fr) auto;
        gap: 1.25rem 1.75rem;
        align-items: center;
        padding-bottom: 1.25rem;
        border-bottom: 1px solid var(--bp-divider, var(--bp-line));
    }

    .bp-brand {
        display: flex;
        align-items: center;
        gap: 0.28em;
        margin: 0.2rem 0 0.35rem;
        font-size: clamp(1.85rem, 2.8vw, 2.45rem);
        font-weight: 800;
        line-height: 1;
        letter-spacing: -0.045em;
        text-transform: uppercase;
        color: var(--bp-ink);
    }

    .bp-word-lead { color: var(--bp-mark); }

    .bp-diamond {
        width: 0.34em;
        height: 0.34em;
        flex: none;
        background: #FF6500;
        transform: rotate(45deg);
    }

    .bp-hello {
        margin: 0;
        font-size: 1.02rem;
        font-weight: 500;
        letter-spacing: -0.02em;
        color: var(--bp-ink);
    }

    .bp-hello strong { font-weight: 700; }

    .bp-meta {
        margin: 0.35rem 0 0;
        color: var(--bp-muted);
        font-size: 0.9rem;
        letter-spacing: -0.01em;
    }

    .bp-meta span { color: var(--bp-dim); }

    .bp-where {
        display: block;
        margin-top: 0.15rem;
        color: var(--bp-dim);
    }

    .bp-ticket {
        width: 220px;
        background-color: var(--bp-ticket-bg);
        color: var(--bp-ticket-ink);
        border: var(--bp-ticket-border);
        border-radius: 0.9rem;
        padding: 0.9rem 1rem;
        box-shadow: var(--bp-panel-shadow);
        transition: border-color 0.15s ease;
    }

    .bp-ticket:hover { border-color: var(--bp-kicker); }

    .bp-ticket .bp-kicker { color: var(--bp-ticket-ink); opacity: 0.62; }

    html.dark .bp-ticket .bp-kicker { color: var(--bp-accent); opacity: 1; }

    .bp-ticket-status {
        margin: 0.2rem 0 0;
        font-size: 1.35rem;
        font-weight: 800;
        letter-spacing: -0.04em;
        line-height: 1.05;
    }

    .bp-ticket.is-open .bp-ticket-status { color: var(--bp-open); }
    .bp-ticket.is-closed .bp-ticket-status { color: var(--bp-closed); }

    .bp-ticket-detail,
    .bp-ticket-money-label {
        margin: 0.35rem 0 0;
        font-size: 0.82rem;
        line-height: 1.3;
    }

    .bp-ticket-money {
        margin: 0.45rem 0 0;
        font-size: 1.25rem;
        font-weight: 800;
        font-variant-numeric: tabular-nums;
        letter-spacing: -0.03em;
        line-height: 1.1;
    }

    .bp-hero-side {
        display: flex;
        align-items: center;
        gap: 0.9rem;
    }

    .bp-ticket-action {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        margin-top: 0.75rem;
        min-height: 2.15rem;
        padding: 0.4rem 0.75rem;
        border-radius: 0.65rem;
        background: var(--bp-cta-bg);
        color: var(--bp-cta-ink);
        font-size: 0.88rem;
        font-weight: 700;
        letter-spacing: -0.02em;
    }

    .bp-cta {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-height: 2.75rem;
        padding: 0.65rem 1rem;
        border-radius: 0.75rem;
        border: 1px solid var(--bp-cta-border);
        background: var(--bp-cta-bg);
        color: var(--bp-cta-ink);
        font-size: 0.92rem;
        font-weight: 700;
        letter-spacing: -0.02em;
        transition: background 0.15s ease, border-color 0.15s ease;
    }

    .bp-cta:hover { filter: brightness(0.96); }

    .bp-stats {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 0.9rem;
    }

    .bp-stat {
        position: relative;
        overflow: hidden;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        gap: 0.85rem;
        min-height: 7.6rem;
        padding: 1.05rem 1.05rem 0.95rem;
        background: var(--bp-card);
        border: 1px solid var(--bp-divider, var(--bp-line));
        border-radius: 0.9rem;
        box-shadow: var(--bp-stat-shadow);
        transition: box-shadow 0.15s ease, border-color 0.15s ease;
    }

    .bp-stat::before {
        content: "";
        position: absolute;
        left: 0.85rem;
        right: 0.85rem;
        top: 0;
        height: 3px;
        border-radius: 0 0 999px 999px;
        background: var(--bp-accent);
    }

    .bp-stat:hover { box-shadow: var(--bp-stat-shadow-hover); }

    .bp-stat.is-ok::before { background: var(--bp-ok); }
    .bp-stat.is-warn::before { background: var(--bp-warn); }
    .bp-stat.is-flat::before { background: var(--bp-dim); }
    .bp-stat.is-cyan::before { background: var(--bp-cyan); }

    .bp-stat-value {
        margin: 0.35rem 0 0;
        font-size: clamp(1.55rem, 2vw, 1.95rem);
        font-weight: 800;
        font-variant-numeric: tabular-nums;
        line-height: 1.05;
        letter-spacing: -0.04em;
        overflow-wrap: anywhere;
    }

    .bp-stat-hint {
        margin: 0;
        color: var(--bp-muted);
        font-size: 0.88rem;
    }

    .bp-stat.is-flat .bp-stat-hint { color: var(--bp-dim); }
    .bp-stat.is-ok .bp-stat-hint { color: var(--bp-ok); }
    .bp-stat.is-warn .bp-stat-hint { color: var(--bp-warn); }
    .bp-stat.is-pink .bp-stat-value { color: var(--bp-value-pink); }
    .bp-stat.is-cyan .bp-stat-value { color: var(--bp-value-cyan); }

    .bp-layout,
    .bp-split {
        display: grid;
        grid-template-columns: minmax(0, 1.55fr) minmax(260px, 0.9fr);
        gap: 0.9rem;
    }

    .bp-panel {
        background: var(--bp-panel-bg);
        border: var(--bp-panel-border);
        box-shadow: var(--bp-panel-shadow);
        border-radius: 0.9rem;
        padding: 1.05rem 1.1rem 1.1rem;
        min-width: 0;
    }

    .bp-head-links {
        display: flex;
        gap: 0.85rem;
    }

    .bp-panel-head {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 0.75rem;
        margin-bottom: 0.9rem;
    }

    .bp-panel-head h2 {
        margin: 0;
        font-size: 0.95rem;
        font-weight: 700;
        letter-spacing: -0.02em;
    }

    .bp-panel-head a {
        color: var(--bp-link);
        font-size: 0.8rem;
        font-weight: 600;
        letter-spacing: -0.01em;
    }

    .bp-chart {
        display: grid;
        grid-template-columns: repeat(14, minmax(0, 1fr));
        gap: 0.35rem;
        height: 168px;
        align-items: end;
        padding-top: 0.4rem;
    }

    .bp-bar {
        display: flex;
        flex-direction: column;
        justify-content: flex-end;
        align-items: center;
        height: 100%;
        gap: 0.35rem;
        min-width: 0;
    }

    .bp-bar-fill {
        width: 100%;
        max-width: 0.85rem;
        border-radius: 999px;
        background: var(--bp-bar);
    }

    .bp-bar.is-empty .bp-bar-fill {
        background: var(--bp-bar-empty);
        box-shadow: none;
        outline: none;
    }

    .bp-bar.is-today .bp-bar-fill {
        background: var(--bp-bar-today);
        box-shadow: inset 0 0 0 1.5px var(--bp-ink);
    }

    html.dark .bp-bar.is-today .bp-bar-fill { box-shadow: none; }

    .bp-bar span {
        font-size: 0.65rem;
        font-weight: 600;
        font-variant-numeric: tabular-nums;
        color: var(--bp-dim);
    }

    .bp-bar.is-today span { color: var(--bp-today-label); }

    .bp-quiet {
        margin: 0.75rem 0 0;
        color: var(--bp-dim);
        font-size: 0.88rem;
    }

    .bp-mix {
        display: flex;
        height: 0.7rem;
        margin-top: 1rem;
        overflow: hidden;
        border-radius: 999px;
        background: var(--bp-mix-track);
        border: var(--bp-mix-border);
    }

    .bp-mix-seg.is-cash { background: var(--bp-ok); }
    .bp-mix-seg.is-transfer { background: var(--bp-cyan); }
    .bp-mix-seg.is-card { background: var(--bp-pay-card); }

    .bp-legend {
        display: flex;
        flex-wrap: wrap;
        gap: 0.7rem 1.1rem;
        margin: 0.75rem 0 0;
        padding: 0;
        list-style: none;
    }

    .bp-legend li {
        display: flex;
        align-items: center;
        gap: 0.4rem;
        color: var(--bp-muted);
        font-size: 0.85rem;
    }

    .bp-legend strong { color: var(--bp-ink); font-weight: 700; }

    .bp-dot {
        width: 0.55rem;
        height: 0.55rem;
        border-radius: 999px;
        background: var(--bp-dim);
    }

    .bp-dot.is-cash { background: var(--bp-ok); }
    .bp-dot.is-transfer { background: var(--bp-cyan); }
    .bp-dot.is-card { background: var(--bp-pay-card); }

    .bp-promos {
        display: flex;
        flex-direction: column;
        gap: 0.5rem;
    }

    .bp-promo {
        display: grid;
        grid-template-columns: auto minmax(0, 1fr);
        gap: 0.7rem;
        align-items: center;
        padding: 0.55rem;
        border-radius: 0.7rem;
        background: var(--bp-promo-bg);
        border: var(--bp-promo-border);
    }

    .bp-promo-badge {
        display: grid;
        place-items: center;
        min-width: 3.1rem;
        height: 2.4rem;
        padding: 0 0.4rem;
        border-radius: 0.45rem;
        background: var(--bp-cta-bg);
        color: var(--bp-cta-ink);
        font-weight: 800;
        letter-spacing: -0.03em;
        font-size: 0.95rem;
        border-radius: 0.55rem;
    }

    .bp-promo strong { display: block; font-size: 0.92rem; }
    .bp-promo span { color: var(--bp-dim); font-size: 0.78rem; }

    .bp-list { display: flex; flex-direction: column; gap: 0.4rem; }

    .bp-row {
        display: grid;
        grid-template-columns: minmax(0, 1fr) auto;
        gap: 0.35rem 0.8rem;
        align-items: center;
        padding: 0.65rem 0.7rem;
        border-radius: 0.75rem;
        background: var(--bp-row-bg);
        border: 1px solid transparent;
        transition: background 0.15s ease;
    }

    .bp-row:hover { background: var(--bp-card); }

    .bp-row-title {
        margin: 0;
        font-weight: 600;
        letter-spacing: -0.02em;
        line-height: 1.3;
    }

    .bp-row-sub {
        margin: 0.12rem 0 0;
        color: var(--bp-dim);
        font-size: 0.8rem;
    }

    .bp-row-money {
        margin: 0;
        font-weight: 800;
        font-variant-numeric: tabular-nums;
        letter-spacing: -0.03em;
        font-size: 0.95rem;
        text-align: right;
    }

    .bp-pill {
        display: inline-flex;
        align-items: center;
        margin-left: 0.35rem;
        padding: 0.05rem 0.4rem;
        border-radius: 999px;
        border: 1px solid currentColor;
        font-size: 0.68rem;
        font-weight: 700;
        letter-spacing: 0.01em;
        text-transform: uppercase;
        vertical-align: 1px;
    }

    .bp-pill.is-cash { color: var(--bp-ok); }
    .bp-pill.is-transfer { color: var(--bp-cyan); }
    .bp-pill.is-card { color: var(--bp-pay-card); }
    .bp-pill.is-cancelled { color: var(--bp-bad); }
    .bp-pill.is-delivery { color: var(--bp-cyan); }
    .bp-pill.is-pickup { color: var(--bp-muted); }

    .bp-product,
    .bp-stock {
        grid-template-columns: auto minmax(0, 1fr) auto;
    }

    .bp-rank,
    .bp-avatar {
        display: grid;
        place-items: center;
        width: 2.4rem;
        height: 2.4rem;
        border-radius: 0.55rem;
        background: var(--bp-chip-bg);
        border: var(--bp-chip-border);
        font-weight: 800;
        font-size: 0.8rem;
        letter-spacing: -0.03em;
        overflow: hidden;
    }

    .bp-avatar img,
    .bp-rank img {
        width: 100%;
        height: 100%;
        object-fit: cover;
    }

    .bp-stock-qty {
        margin: 0;
        text-align: right;
        font-weight: 800;
        font-variant-numeric: tabular-nums;
        font-size: 1.05rem;
        letter-spacing: -0.03em;
        color: var(--bp-warn);
    }

    .bp-stock-qty.is-out { color: var(--bp-bad); }

    .bp-stock-qty small {
        display: block;
        font-weight: 600;
        font-size: 0.68rem;
        letter-spacing: 0;
        color: var(--bp-dim);
    }

    .bp-empty {
        margin: 0;
        padding: 0.85rem 0.2rem 0.3rem;
        color: var(--bp-dim);
    }

    @media (max-width: 1100px) {
        .bp-hero,
        .bp-stats,
        .bp-layout,
        .bp-split {
            grid-template-columns: 1fr 1fr;
        }

        .bp-hero { align-items: stretch; }
        .bp-hero-copy,
        .bp-hero-side { grid-column: 1 / -1; }
    }

    @media (max-width: 720px) {
        .bp-hero,
        .bp-stats,
        .bp-layout,
        .bp-split {
            grid-template-columns: 1fr;
        }

        .bp-ticket { width: auto; }
        .bp-chart { height: 140px; gap: 0.2rem; }
        .bp-bar span { font-size: 0.58rem; }
    }

    @media (prefers-reduced-motion: reduce) {
        .bp-dash * { transition: none !important; }
    }

    .bp-mix-seg.is-debit { background: #d97706; }
    .bp-mix-seg.is-credit { background: #dc2626; }
    .bp-dot.is-debit { background: #d97706; }
    .bp-dot.is-credit { background: #dc2626; }
    .bp-pill.is-debit { color: #d97706; }
    .bp-pill.is-credit { color: #dc2626; }
    .bp-pill.is-mixed { color: var(--bp-muted); }

</style>
