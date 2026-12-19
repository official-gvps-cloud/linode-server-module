{{-- Enhanced checkout Region picker: an interactive world map backed by the
     existing PNLCS configurable-option select. The native select stays in the
     form (hidden only after this script mounts) so values, validation and the
     store price calculation are unchanged. Without JavaScript it remains the
     normal dropdown. Coastlines: Natural Earth 1:110m land (public domain). --}}
<style>
    .ln-region-picker {
        --lnrm-accent: var(--ln-accent, var(--cz-primary, var(--primary, #246bb2)));
        --lnrm-ink: var(--cz-ink, var(--text, #101828));
        --lnrm-muted: var(--cz-muted, var(--muted, #667085));
        --lnrm-line: var(--cz-line, var(--border, #dfe4ec));
        --lnrm-card: var(--cz-card, var(--card, #ffffff));
        --lnrm-soft: var(--cz-primary-soft, #edf4ff);
        --lnrm-input: var(--cz-input-bg, #ffffff);
        --lnrm-ocean-hi: #f2f8ff;
        --lnrm-ocean-lo: #dfebf8;
        --lnrm-land: #c9dbee;
        --lnrm-land-line: #b3c8df;
        --lnrm-grat: rgba(67, 103, 142, 0.16);
        --lnrm-map-label: rgba(61, 90, 124, 0.48);
        --lnrm-marker: #506a85;
        --lnrm-tip-bg: #101828;
        --lnrm-tip-ink: #f8fafc;
        display: block;
        margin: 10px 0 4px;
        color: var(--lnrm-ink);
        font-family: inherit;
        border: 1px solid var(--lnrm-line);
        border-radius: 16px;
        background: var(--lnrm-card);
        box-shadow: var(--cz-shadow-sm, 0 1px 2px rgba(10, 12, 14, 0.04));
        overflow: hidden;
    }
    .ln-region-picker *, .ln-region-picker *::before, .ln-region-picker *::after { box-sizing: border-box; }
    .ln-region-picker [hidden] { display: none !important; }
    html[data-theme="dark"] .ln-region-picker, html.dark .ln-region-picker, body.dark .ln-region-picker {
        --lnrm-ink: var(--cz-ink, var(--text, #edf2f7));
        --lnrm-muted: var(--cz-muted, var(--muted, #9aa8ba));
        --lnrm-line: var(--cz-line, var(--border, #2a3748));
        --lnrm-card: var(--cz-card, var(--card, #111a26));
        --lnrm-soft: var(--cz-primary-soft, #17283d);
        --lnrm-input: var(--cz-input-bg, #0d1724);
        --lnrm-ocean-hi: #193552;
        --lnrm-ocean-lo: #0b1826;
        --lnrm-land: #2a4259;
        --lnrm-land-line: #3b5873;
        --lnrm-grat: rgba(165, 196, 226, 0.12);
        --lnrm-map-label: rgba(180, 206, 232, 0.34);
        --lnrm-marker: #9ec5ec;
        --lnrm-tip-bg: #f1f5f9;
        --lnrm-tip-ink: #0f172a;
        --lnrm-accent: var(--ln-accent, var(--cz-primary, var(--primary, #6aa9f4)));
    }
    @media (prefers-color-scheme: dark) {
        html:not([data-theme="light"]) .ln-region-picker {
            --lnrm-ink: var(--cz-ink, var(--text, #edf2f7));
            --lnrm-muted: var(--cz-muted, var(--muted, #9aa8ba));
            --lnrm-line: var(--cz-line, var(--border, #2a3748));
            --lnrm-card: var(--cz-card, var(--card, #111a26));
            --lnrm-soft: var(--cz-primary-soft, #17283d);
            --lnrm-input: var(--cz-input-bg, #0d1724);
            --lnrm-ocean-hi: #193552;
            --lnrm-ocean-lo: #0b1826;
            --lnrm-land: #2a4259;
            --lnrm-land-line: #3b5873;
            --lnrm-grat: rgba(165, 196, 226, 0.12);
            --lnrm-map-label: rgba(180, 206, 232, 0.34);
            --lnrm-marker: #9ec5ec;
            --lnrm-tip-bg: #f1f5f9;
            --lnrm-tip-ink: #0f172a;
            --lnrm-accent: var(--ln-accent, var(--cz-primary, var(--primary, #6aa9f4)));
        }
    }
    .ln-rm-native {
        position: absolute !important;
        width: 1px !important;
        height: 1px !important;
        padding: 0 !important;
        margin: -1px !important;
        overflow: hidden !important;
        clip: rect(0 0 0 0) !important;
        clip-path: inset(50%) !important;
        white-space: nowrap !important;
        border: 0 !important;
        opacity: 0 !important;
    }
    .ln-rm-head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 12px;
        padding: 13px 16px 12px;
        border-bottom: 1px solid var(--lnrm-line);
        background: linear-gradient(180deg, var(--lnrm-soft), transparent);
    }
    .ln-rm-kicker {
        display: block;
        font-size: 10px;
        font-weight: 700;
        letter-spacing: 0.09em;
        line-height: 1.3;
        text-transform: uppercase;
        color: var(--lnrm-muted);
    }
    .ln-rm-selected-row { display: flex; align-items: center; flex-wrap: wrap; gap: 7px; margin-top: 3px; }
    .ln-rm-pin {
        width: 9px; height: 9px; flex: 0 0 auto; border-radius: 50%;
        background: var(--lnrm-accent);
        box-shadow: 0 0 0 3px color-mix(in srgb, var(--lnrm-accent) 18%, transparent);
    }
    .ln-rm-selected-label { font-size: 15px; font-weight: 700; letter-spacing: -0.01em; line-height: 1.35; }
    .ln-rm-price {
        padding: 2px 6px; border-radius: 999px;
        background: color-mix(in srgb, var(--lnrm-accent) 12%, transparent);
        color: var(--lnrm-accent);
        font-size: 11px; font-weight: 700; white-space: nowrap;
    }
    .ln-rm-selected-note { display: block; margin-top: 3px; color: var(--lnrm-muted); font-size: 11.5px; line-height: 1.45; }
    .ln-rm-total { padding-top: 2px; color: var(--lnrm-muted); font-size: 11.5px; white-space: nowrap; }
    .ln-rm-body { padding: 12px 14px 14px; }
    .ln-rm-map {
        position: relative; width: 100%; border-radius: 13px; background: var(--lnrm-ocean-lo);
        isolation: isolate; user-select: none; -webkit-user-select: none;
    }
    .ln-rm-map[data-zoomed="true"] { cursor: grab; touch-action: none; }
    .ln-rm-map.is-dragging { cursor: grabbing; }
    .ln-rm-svg { display: block; width: 100%; height: auto; border-radius: 13px; overflow: hidden; }
    .ln-rm-stop-hi { stop-color: var(--lnrm-ocean-hi); }
    .ln-rm-stop-lo { stop-color: var(--lnrm-ocean-lo); }
    .ln-rm-land { fill: var(--lnrm-land); stroke: var(--lnrm-land-line); stroke-width: 0.45; stroke-linejoin: round; vector-effect: non-scaling-stroke; }
    .ln-rm-grat path { fill: none; stroke: var(--lnrm-grat); stroke-width: 0.55; vector-effect: non-scaling-stroke; }
    .ln-rm-grat .ln-rm-equator { stroke-dasharray: 2 4; }
    .ln-rm-continent {
        fill: var(--lnrm-map-label); font-family: inherit; font-size: 9.5px; font-weight: 700;
        letter-spacing: 1.5px; text-anchor: middle; pointer-events: none;
    }
    .ln-rm-map[data-zoomed="true"] .ln-rm-continent { opacity: 0; }
    .ln-rm-markers { position: absolute; inset: 0; z-index: 2; pointer-events: none; }
    .ln-rm-marker {
        position: absolute; transform: translate(-50%, -50%);
        width: 28px; height: 28px; padding: 0; border: 0; background: none;
        display: flex; align-items: center; justify-content: center;
        color: var(--lnrm-accent); font: inherit; cursor: pointer;
        pointer-events: auto; z-index: 2; -webkit-tap-highlight-color: transparent;
    }
    .ln-rm-marker[hidden] { display: none; }
    .ln-rm-marker:hover, .ln-rm-marker:focus-visible, .ln-rm-marker[data-selected="true"] { z-index: 5; }
    .ln-rm-marker:focus-visible { outline: none; }
    .ln-rm-marker-core {
        position: relative; display: inline-flex; align-items: center; justify-content: center;
        width: 11px; height: 11px; border-radius: 50%;
        background: var(--lnrm-marker); border: 2px solid var(--lnrm-card);
        color: var(--lnrm-card); font-size: 10px; font-weight: 800; line-height: 1;
        box-shadow: 0 2px 6px rgba(10, 20, 35, 0.3);
        transition: transform 0.16s ease, background 0.16s ease, box-shadow 0.16s ease, color 0.16s ease;
    }
    .ln-rm-marker--cluster .ln-rm-marker-core {
        width: auto; min-width: 19px; height: 19px; padding: 0 4px; border-radius: 999px;
        background: var(--lnrm-card); border: 2px solid var(--lnrm-accent); color: var(--lnrm-accent);
        box-shadow: 0 2px 8px rgba(10, 20, 35, 0.24);
    }
    .ln-rm-marker:hover .ln-rm-marker-core, .ln-rm-marker:focus-visible .ln-rm-marker-core {
        transform: scale(1.22); background: var(--lnrm-accent); border-color: var(--lnrm-card); color: #fff;
        box-shadow: 0 3px 10px rgba(10, 20, 35, 0.32);
    }
    .ln-rm-marker:focus-visible .ln-rm-marker-core { outline: 2px solid var(--lnrm-accent); outline-offset: 2px; }
    .ln-rm-marker[data-selected="true"] .ln-rm-marker-core {
        background: var(--lnrm-accent); border-color: var(--lnrm-card); color: #fff;
        box-shadow: 0 0 0 4px color-mix(in srgb, var(--lnrm-accent) 20%, transparent), 0 3px 10px rgba(10, 20, 35, 0.32);
    }
    .ln-rm-marker[data-selected="true"]::before {
        content: ""; position: absolute; inset: 3px; border-radius: 999px;
        border: 2px solid var(--lnrm-accent); opacity: 0.5; pointer-events: none;
        animation: ln-rm-pulse 2.3s ease-out infinite;
    }
    .ln-rm-marker--cluster[data-selected="true"]::before { inset: 1px; }
    .ln-rm-marker-label {
        position: absolute; left: 50%; bottom: calc(100% + 1px); transform: translate(-50%, 4px);
        max-width: 190px; padding: 4px 8px; border-radius: 7px;
        background: var(--lnrm-tip-bg); color: var(--lnrm-tip-ink);
        font-size: 11px; font-weight: 600; line-height: 1.25; white-space: nowrap;
        overflow: hidden; text-overflow: ellipsis; pointer-events: none;
        opacity: 0; transition: opacity 0.14s ease, transform 0.14s ease;
        box-shadow: 0 4px 12px rgba(10, 20, 35, 0.24); z-index: 6;
    }
    .ln-rm-marker:hover .ln-rm-marker-label, .ln-rm-marker:focus-visible .ln-rm-marker-label,
    .ln-rm-marker[data-selected="true"] .ln-rm-marker-label, .ln-rm-marker[aria-expanded="true"] .ln-rm-marker-label {
        opacity: 1; transform: translate(-50%, 0);
    }
    .ln-rm-marker[data-side~="e"] .ln-rm-marker-label { left: auto; right: -2px; transform: translate(0, 4px); }
    .ln-rm-marker[data-side~="e"]:hover .ln-rm-marker-label, .ln-rm-marker[data-side~="e"]:focus-visible .ln-rm-marker-label,
    .ln-rm-marker[data-side~="e"][data-selected="true"] .ln-rm-marker-label, .ln-rm-marker[data-side~="e"][aria-expanded="true"] .ln-rm-marker-label { transform: translate(0, 0); }
    .ln-rm-marker[data-side~="w"] .ln-rm-marker-label { left: -2px; transform: translate(0, 4px); }
    .ln-rm-marker[data-side~="w"]:hover .ln-rm-marker-label, .ln-rm-marker[data-side~="w"]:focus-visible .ln-rm-marker-label,
    .ln-rm-marker[data-side~="w"][data-selected="true"] .ln-rm-marker-label, .ln-rm-marker[data-side~="w"][aria-expanded="true"] .ln-rm-marker-label { transform: translate(0, 0); }
    .ln-rm-marker[data-side~="n"] .ln-rm-marker-label { bottom: auto; top: calc(100% + 1px); }
    @keyframes ln-rm-pulse {
        0% { transform: scale(0.85); opacity: 0.55; }
        70%, 100% { transform: scale(1.9); opacity: 0; }
    }
    .ln-rm-zoom {
        position: absolute; left: 10px; bottom: 10px; z-index: 8;
        display: flex; flex-direction: column; gap: 1px; padding: 3px;
        border: 1px solid var(--lnrm-line); border-radius: 10px;
        background: color-mix(in srgb, var(--lnrm-card) 92%, transparent);
        box-shadow: 0 4px 14px rgba(10, 20, 35, 0.16); backdrop-filter: blur(6px);
    }
    .ln-rm-zoom-btn {
        display: inline-flex; align-items: center; justify-content: center;
        width: 28px; height: 28px; padding: 0; border: 0; border-radius: 7px;
        background: transparent; color: var(--lnrm-ink); font: 700 16px/1 ui-sans-serif, system-ui, sans-serif;
        cursor: pointer;
    }
    .ln-rm-zoom-btn:hover:not(:disabled) { background: var(--lnrm-soft); color: var(--lnrm-accent); }
    .ln-rm-zoom-btn:focus-visible { outline: 2px solid var(--lnrm-accent); outline-offset: -2px; }
    .ln-rm-zoom-btn:disabled { opacity: 0.35; cursor: default; }
    .ln-rm-zoom-btn[hidden] { display: none; }
    .ln-rm-zoom-reset { font-size: 14px; }
    .ln-rm-menu {
        position: absolute; z-index: 12; width: 240px; max-width: calc(100% - 16px);
        padding: 6px; border: 1px solid var(--lnrm-line); border-radius: 12px;
        background: var(--lnrm-card); color: var(--lnrm-ink);
        box-shadow: 0 14px 38px rgba(10, 20, 35, 0.28); overflow: auto; overscroll-behavior: contain;
    }
    .ln-rm-menu[hidden] { display: none; }
    .ln-rm-menu-head {
        padding: 4px 7px 6px; color: var(--lnrm-muted); font-size: 10.5px; font-weight: 700;
        letter-spacing: 0.06em; text-transform: uppercase;
    }
    .ln-rm-menu-item {
        display: flex; align-items: center; justify-content: space-between; gap: 8px;
        width: 100%; padding: 7px 8px; border: 0; border-radius: 8px;
        background: transparent; color: inherit; font: inherit; text-align: left; cursor: pointer;
    }
    .ln-rm-menu-item:hover, .ln-rm-menu-item:focus-visible { background: var(--lnrm-soft); outline: none; }
    .ln-rm-menu-item:focus-visible { box-shadow: inset 0 0 0 2px var(--lnrm-accent); }
    .ln-rm-menu-item[aria-checked="true"] { background: color-mix(in srgb, var(--lnrm-accent) 11%, transparent); }
    .ln-rm-menu-main { display: flex; flex-direction: column; gap: 1px; min-width: 0; }
    .ln-rm-menu-name { font-size: 12.5px; font-weight: 650; line-height: 1.3; overflow-wrap: anywhere; }
    .ln-rm-menu-sub { color: var(--lnrm-muted); font-size: 10.5px; line-height: 1.35; }
    .ln-rm-menu-side { display: flex; align-items: center; gap: 5px; flex: 0 0 auto; }
    .ln-rm-menu-check { color: var(--lnrm-accent); font-size: 12px; font-weight: 800; opacity: 0; }
    .ln-rm-menu-item[aria-checked="true"] .ln-rm-menu-check { opacity: 1; }
    .ln-rm-map-foot {
        display: flex; align-items: center; flex-wrap: wrap; gap: 6px 14px;
        margin-top: 8px; color: var(--lnrm-muted); font-size: 10.5px; line-height: 1.4;
    }
    .ln-rm-legend { display: inline-flex; align-items: center; gap: 5px; }
    .ln-rm-swatch { width: 8px; height: 8px; border-radius: 50%; display: inline-block; }
    .ln-rm-swatch--idle { background: var(--lnrm-marker); }
    .ln-rm-swatch--pick { background: var(--lnrm-accent); box-shadow: 0 0 0 2px color-mix(in srgb, var(--lnrm-accent) 20%, transparent); }
    .ln-rm-credit { margin-left: auto; opacity: 0.85; }
    .ln-rm-tools { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-top: 12px; }
    .ln-rm-search-box { position: relative; flex: 1 1 230px; min-width: 0; }
    .ln-rm-search-label {
        display: block; margin-bottom: 5px; color: var(--lnrm-muted);
        font-size: 10.5px; font-weight: 700; letter-spacing: 0.07em; text-transform: uppercase;
    }
    .ln-rm-search-icon {
        position: absolute; left: 11px; top: calc(50% + 10px); width: 15px; height: 15px;
        transform: translateY(-50%); color: var(--lnrm-muted); pointer-events: none;
    }
    .ln-rm-search {
        display: block; width: 100%; height: 38px; padding: 0 34px 0 33px;
        border: 1px solid var(--lnrm-line); border-radius: 10px;
        background: var(--lnrm-input); color: var(--lnrm-ink);
        font: inherit; font-size: 13px; line-height: 1.4;
        -webkit-appearance: none; appearance: none;
    }
    .ln-rm-search::-webkit-search-cancel-button, .ln-rm-search::-webkit-search-decoration { -webkit-appearance: none; appearance: none; }
    .ln-rm-search::placeholder { color: var(--lnrm-muted); opacity: 0.85; }
    .ln-rm-search:hover { border-color: color-mix(in srgb, var(--lnrm-accent) 45%, var(--lnrm-line)); }
    .ln-rm-search:focus {
        outline: none; border-color: var(--lnrm-accent);
        box-shadow: 0 0 0 3px color-mix(in srgb, var(--lnrm-accent) 18%, transparent);
    }
    .ln-rm-clear {
        position: absolute; right: 6px; top: calc(50% + 10px); transform: translateY(-50%);
        display: inline-flex; align-items: center; justify-content: center;
        width: 26px; height: 26px; padding: 0; border: 0; border-radius: 7px;
        background: transparent; color: var(--lnrm-muted); font: 400 17px/1 system-ui, sans-serif; cursor: pointer;
    }
    .ln-rm-clear:hover { background: var(--lnrm-soft); color: var(--lnrm-ink); }
    .ln-rm-clear:focus-visible { outline: 2px solid var(--lnrm-accent); outline-offset: -2px; }
    .ln-rm-clear[hidden] { display: none; }
    .ln-rm-list-meta {
        display: flex; align-items: center; justify-content: space-between; gap: 10px;
        margin: 10px 2px 6px; color: var(--lnrm-muted); font-size: 11px; line-height: 1.4;
    }
    .ln-rm-kbd-hint { font-size: 10.5px; white-space: nowrap; opacity: 0.85; }
    .ln-rm-list {
        position: relative; display: grid; grid-template-columns: repeat(auto-fill, minmax(min(230px, 100%), 1fr));
        gap: 6px; max-height: 188px; overflow: auto; padding: 2px;
        scrollbar-width: thin; scrollbar-color: var(--lnrm-line) transparent; overscroll-behavior: contain;
    }
    .ln-rm-option {
        display: flex; align-items: center; justify-content: space-between; gap: 8px;
        width: 100%; min-width: 0; padding: 7px 9px; border: 1px solid var(--lnrm-line); border-radius: 9px;
        background: var(--lnrm-card); color: inherit; font: inherit; text-align: left; cursor: pointer;
        transition: border-color 0.12s ease, background 0.12s ease;
    }
    .ln-rm-option:hover { border-color: color-mix(in srgb, var(--lnrm-accent) 45%, var(--lnrm-line)); background: var(--lnrm-soft); }
    .ln-rm-option[aria-selected="true"] {
        border-color: var(--lnrm-accent); background: var(--lnrm-soft);
        box-shadow: inset 0 0 0 1px var(--lnrm-accent);
    }
    .ln-rm-option.is-active { outline: 2px solid var(--lnrm-accent); outline-offset: -2px; }
    .ln-rm-option:focus-visible { outline: 2px solid var(--lnrm-accent); outline-offset: -2px; }
    .ln-rm-opt-main { display: flex; flex-direction: column; gap: 1px; min-width: 0; }
    .ln-rm-opt-name { font-size: 12.5px; font-weight: 650; line-height: 1.3; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .ln-rm-opt-sub { color: var(--lnrm-muted); font-size: 10.5px; line-height: 1.35; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .ln-rm-opt-side { display: flex; align-items: center; gap: 4px; flex: 0 0 auto; }
    .ln-rm-opt-check { color: var(--lnrm-accent); font-size: 11px; font-weight: 800; opacity: 0; }
    .ln-rm-option[aria-selected="true"] .ln-rm-opt-check { opacity: 1; }
    .ln-rm-empty, .ln-rm-offmap { margin: 10px 2px 0; color: var(--lnrm-muted); font-size: 12px; line-height: 1.5; }
    .ln-rm-empty[hidden], .ln-rm-offmap[hidden] { display: none; }
    .ln-rm-live {
        position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px;
        overflow: hidden; clip: rect(0 0 0 0); clip-path: inset(50%); white-space: nowrap; border: 0;
    }
    @media (max-width: 560px) {
        .ln-rm-head { padding: 11px 12px 10px; }
        .ln-rm-body { padding: 10px 10px 12px; }
        .ln-rm-selected-label { font-size: 14px; }
        .ln-rm-list { max-height: 166px; }
        .ln-rm-kbd-hint { display: none; }
        .ln-rm-credit { margin-left: 0; }
        .ln-rm-zoom-btn { width: 30px; height: 30px; }
        .ln-rm-menu { width: 224px; }
    }
    @media (prefers-reduced-motion: reduce) {
        .ln-region-picker *, .ln-region-picker *::before, .ln-region-picker *::after {
            animation-duration: 0.001ms !important; animation-iteration-count: 1 !important; transition-duration: 0.001ms !important;
        }
    }
</style>
@php
    // Compiled Blade runs from storage/framework/views, so __DIR__ there points
    // at the view cache rather than this module. Resolve the asset from the
    // module class location, which is stable wherever the module is installed.
    $lnRegionMapModuleFile = (new \ReflectionClass(\Modules\Servers\Linode\LinodeModule::class))->getFileName();
    $lnRegionMapSvgPath = $lnRegionMapModuleFile
        ? dirname($lnRegionMapModuleFile).'/resources/views/checkout-region-map-world.svg'
        : '';
    $lnRegionMapSvg = $lnRegionMapSvgPath !== '' && is_file($lnRegionMapSvgPath)
        ? file_get_contents($lnRegionMapSvgPath)
        : '';
@endphp
<template id="ln-region-map-template">
    <div class="ln-region-picker" data-linode-region-map role="group" aria-label="Deployment region picker">
        <div class="ln-rm-head">
            <div class="ln-rm-selected">
                <span class="ln-rm-kicker">Selected location</span>
                <div class="ln-rm-selected-row">
                    <span class="ln-rm-pin" aria-hidden="true"></span>
                    <span class="ln-rm-selected-label" data-ln-rm-selected-label></span>
                    <span class="ln-rm-price" data-ln-rm-selected-price hidden></span>
                </div>
                <span class="ln-rm-selected-note" data-ln-rm-selected-note hidden></span>
            </div>
            <span class="ln-rm-total" data-ln-rm-total></span>
        </div>
        <div class="ln-rm-body">
            <div class="ln-rm-map" data-ln-rm-map>
                {!! $lnRegionMapSvg !!}
                <div class="ln-rm-markers" data-ln-rm-markers></div>
                <div class="ln-rm-zoom" role="group" aria-label="Map zoom">
                    <button type="button" class="ln-rm-zoom-btn" data-ln-rm-zoom-in aria-label="Zoom in" title="Zoom in">+</button>
                    <button type="button" class="ln-rm-zoom-btn" data-ln-rm-zoom-out aria-label="Zoom out" title="Zoom out">&minus;</button>
                    <button type="button" class="ln-rm-zoom-btn ln-rm-zoom-reset" data-ln-rm-zoom-reset aria-label="Reset map view" title="Reset map view" hidden>&#8634;</button>
                </div>
                <div class="ln-rm-menu" data-ln-rm-menu role="menu" aria-label="Choose a datacenter" hidden></div>
            </div>
            <div class="ln-rm-map-foot">
                <span class="ln-rm-legend"><span class="ln-rm-swatch ln-rm-swatch--idle"></span>Available</span>
                <span class="ln-rm-legend"><span class="ln-rm-swatch ln-rm-swatch--pick"></span>Selected</span>
                <span class="ln-rm-credit">Coastlines: Natural Earth (public domain)</span>
            </div>
            <div class="ln-rm-tools">
                <div class="ln-rm-search-box">
                    <label class="ln-rm-search-label" data-ln-rm-search-label>Search locations</label>
                    <svg class="ln-rm-search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.6-3.6"/></svg>
                    <input type="search" class="ln-rm-search" data-ln-rm-search placeholder="City or country" autocomplete="off" autocapitalize="off" spellcheck="false" role="combobox" aria-autocomplete="list" aria-expanded="true">
                    <button type="button" class="ln-rm-clear" data-ln-rm-clear aria-label="Clear search" hidden>&times;</button>
                </div>
            </div>
            <div class="ln-rm-list-meta">
                <span data-ln-rm-count></span>
                <span class="ln-rm-kbd-hint" aria-hidden="true">Arrow keys browse &middot; Enter picks</span>
            </div>
            <div class="ln-rm-list" data-ln-rm-list role="listbox" aria-label="Available regions"></div>
            <p class="ln-rm-empty" data-ln-rm-empty hidden>No locations match your search.</p>
            <p class="ln-rm-offmap" data-ln-rm-offmap hidden></p>
        </div>
        <div class="ln-rm-live" data-ln-rm-live role="status" aria-live="polite" aria-atomic="true"></div>
    </div>
</template>
<script>
(function () {
    'use strict';

    // All Linode regions, with approximate metro coordinates in degrees.
    var REGIONS = {
        'gb-lon': { lat: 51.5074, lon: -0.1278, metro: 'London', country: 'United Kingdom', area: 'Europe' },
        'se-sto': { lat: 59.3293, lon: 18.0686, metro: 'Stockholm', country: 'Sweden', area: 'Europe' },
        'es-mad': { lat: 40.4168, lon: -3.7038, metro: 'Madrid', country: 'Spain', area: 'Europe' },
        'in-maa': { lat: 13.0827, lon: 80.2707, metro: 'Chennai', country: 'India', area: 'Asia' },
        'jp-osa': { lat: 34.6937, lon: 135.5023, metro: 'Osaka', country: 'Japan', area: 'Asia' },
        'it-mil': { lat: 45.4642, lon: 9.1900, metro: 'Milan', country: 'Italy', area: 'Europe' },
        'us-mia': { lat: 25.7617, lon: -80.1918, metro: 'Miami', country: 'United States', area: 'North America' },
        'id-cgk': { lat: -6.2088, lon: 106.8456, metro: 'Jakarta', country: 'Indonesia', area: 'Asia' },
        'us-lax': { lat: 34.0522, lon: -118.2437, metro: 'Los Angeles', country: 'United States', area: 'North America' },
        'nl-ams': { lat: 52.3676, lon: 4.9041, metro: 'Amsterdam', country: 'Netherlands', area: 'Europe' },
        'au-mel': { lat: -37.8136, lon: 144.9631, metro: 'Melbourne', country: 'Australia', area: 'Oceania' },
        'in-bom-2': { lat: 19.0760, lon: 72.8777, metro: 'Mumbai', country: 'India', area: 'Asia' },
        'de-fra-2': { lat: 50.1109, lon: 8.6821, metro: 'Frankfurt', country: 'Germany', area: 'Europe' },
        'sg-sin-2': { lat: 1.3521, lon: 103.8198, metro: 'Singapore', country: 'Singapore', area: 'Asia' },
        'jp-tyo-3': { lat: 35.6762, lon: 139.6503, metro: 'Tokyo', country: 'Japan', area: 'Asia' },
        'us-iad-2': { lat: 38.9072, lon: -77.0369, metro: 'Washington', country: 'United States', area: 'North America' },
        'fr-par-2': { lat: 48.8566, lon: 2.3522, metro: 'Paris', country: 'France', area: 'Europe' },
        'br-gru': { lat: -23.5505, lon: -46.6333, metro: 'Sao Paulo', country: 'Brazil', area: 'South America' },
        'us-sea': { lat: 47.6062, lon: -122.3321, metro: 'Seattle', country: 'United States', area: 'North America' },
        'fr-par': { lat: 48.8566, lon: 2.3522, metro: 'Paris', country: 'France', area: 'Europe' },
        'us-ord': { lat: 41.8781, lon: -87.6298, metro: 'Chicago', country: 'United States', area: 'North America' },
        'us-iad': { lat: 38.9072, lon: -77.0369, metro: 'Washington', country: 'United States', area: 'North America' },
        'ap-southeast': { lat: -33.8688, lon: 151.2093, metro: 'Sydney', country: 'Australia', area: 'Oceania' },
        'ca-central': { lat: 43.6532, lon: -79.3832, metro: 'Toronto', country: 'Canada', area: 'North America' },
        'ap-west': { lat: 19.0760, lon: 72.8777, metro: 'Mumbai', country: 'India', area: 'Asia' },
        'us-central': { lat: 32.7767, lon: -96.7970, metro: 'Dallas', country: 'United States', area: 'North America' },
        'ap-northeast': { lat: 35.6762, lon: 139.6503, metro: 'Tokyo', country: 'Japan', area: 'Asia' },
        'eu-central': { lat: 50.1109, lon: 8.6821, metro: 'Frankfurt', country: 'Germany', area: 'Europe' },
        'ap-south': { lat: 1.3521, lon: 103.8198, metro: 'Singapore', country: 'Singapore', area: 'Asia' },
        'eu-west': { lat: 51.5074, lon: -0.1278, metro: 'London', country: 'United Kingdom', area: 'Europe' },
        'us-southeast': { lat: 33.7490, lon: -84.3880, metro: 'Atlanta', country: 'United States', area: 'North America' },
        'us-west': { lat: 37.5485, lon: -121.9886, metro: 'Fremont', country: 'United States', area: 'North America' },
        'us-east': { lat: 40.7357, lon: -74.1724, metro: 'Newark', country: 'United States', area: 'North America' }
    };

    // Fallback when an older/admin-edited option label omits the "(code)" suffix.
    var ALIASES = {
        'london 2 uk': 'gb-lon', 'stockholm se': 'se-sto', 'madrid es': 'es-mad', 'chennai in': 'in-maa',
        'osaka jp': 'jp-osa', 'milan it': 'it-mil', 'miami fl': 'us-mia', 'jakarta id': 'id-cgk',
        'los angeles ca': 'us-lax', 'amsterdam nl': 'nl-ams', 'melbourne au': 'au-mel', 'mumbai 2 in': 'in-bom-2',
        'frankfurt 2 de': 'de-fra-2', 'singapore 2 sg': 'sg-sin-2', 'tokyo 3 jp': 'jp-tyo-3',
        'washington 2 dc': 'us-iad-2', 'paris 2 fr': 'fr-par-2', 'sao paulo br': 'br-gru', 'seattle wa': 'us-sea',
        'paris fr': 'fr-par', 'chicago il': 'us-ord', 'washington dc': 'us-iad', 'sydney au': 'ap-southeast',
        'toronto ca': 'ca-central', 'mumbai in': 'ap-west', 'dallas tx': 'us-central', 'tokyo 2 jp': 'ap-northeast',
        'frankfurt de': 'eu-central', 'singapore sg': 'ap-south', 'london uk': 'eu-west',
        'atlanta ga': 'us-southeast', 'fremont ca': 'us-west', 'newark nj': 'us-east', 'newark us': 'us-east'
    };

    var template = document.getElementById('ln-region-map-template');
    if (!template) { return; }

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined && text !== null) { node.textContent = text; }
        return node;
    }
    function normalize(value) {
        return String(value || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\s+/g, ' ').trim();
    }
    function clamp(value, min, max) { return Math.max(min, Math.min(max, value)); }
    function project(meta) {
        return { x: (meta.lon + 180) / 360 * 1000, y: (84 - meta.lat) / 144 * 400 };
    }
    function parseOption(option, index) {
        if (option.disabled || option.value === '') { return null; }
        var text = (option.textContent || '').trim().replace(/\s+/g, ' ');
        var label = (option.getAttribute('data-label') || text).trim().replace(/\s+/g, ' ');
        if (!label) { return null; }
        var priceMatch = text.match(/\(\+[^)]*\)\s*$/);
        var price = priceMatch ? priceMatch[0].trim() : '';
        var clean = label.replace(/\s*\(\+[^)]*\)\s*$/, '').trim();
        var base = clean;
        var code = '';
        var match = clean.match(/^(.*?)\s*\(([^()]+)\)\s*$/);
        if (match && /^[a-z0-9][a-z0-9-]*$/i.test(match[2].trim())) {
            base = match[1].trim();
            code = match[2].trim().toLowerCase();
        }
        var meta = REGIONS[code] || null;
        if (!meta) {
            var alias = ALIASES[normalize(base)];
            if (alias && REGIONS[alias]) { meta = REGIONS[alias]; code = alias; }
        }
        var point = meta ? project(meta) : null;
        return {
            option: option, value: String(option.value), index: index,
            label: label, base: base || label, code: code, meta: meta,
            country: meta ? meta.country : '', area: meta ? meta.area : '', metro: meta ? meta.metro : '',
            price: price, x: point ? point.x : 0, y: point ? point.y : 0,
            haystack: normalize([clean, base, code, meta ? meta.country : '', meta ? meta.area : '', meta ? meta.metro : ''].join(' '))
        };
    }

    var uid = 0;

    function mount(select) {
        if (select.dataset.lnRegionMapReady || select.closest('[data-linode-region-map]')) { return; }
        var group = select.closest('.form-group') || select.parentElement;
        if (!group) { return; }
        var options = [];
        Array.prototype.forEach.call(select.options, function (option, index) {
            var parsed = parseOption(option, index);
            if (parsed) { options.push(parsed); }
        });
        if (!options.length) { return; }
        var fragment = template.content.cloneNode(true);
        var root = fragment.querySelector('[data-linode-region-map]');
        if (!root) { return; }
        // The map SVG is inlined by the view. If it is missing, leave the
        // native select visible and enabled instead of mounting a picker that
        // cannot render (applyView needs the SVG root).
        var svg = root.querySelector('.ln-rm-svg');
        if (!svg) { return; }
        select.dataset.lnRegionMapReady = '1';
        uid += 1;

        // The native PNLCS summary prints the option's data-label, which still
        // contains the provider code in parentheses. Clients only need the city
        // name, so hide just that trailing code in the summary rows. The value
        // submitted to the cart and the code used for mapping/search stay put.
        function stripSummaryCode() {
            var summary = select.closest('.config-layout')?.querySelector(':scope > .order-summary') || document.querySelector('.order-summary');
            if (!summary) { return; }
            summary.querySelectorAll('.summary-row').forEach(function (row) {
                var first = row.firstElementChild;
                if (!first || first.textContent.trim().toLowerCase() !== 'region') { return; }
                var value = row.lastElementChild;
                if (!value) { return; }
                var stripped = false;
                Array.prototype.forEach.call(value.childNodes, function (node) {
                    if (stripped || node.nodeType !== 3) { return; }
                    var clean = node.nodeValue.replace(/\s*\([a-z0-9-]+\)\s*$/i, '');
                    if (clean !== node.nodeValue) {
                        node.nodeValue = clean;
                        stripped = true;
                    }
                });
            });
        }
        function watchSummary() {
            var summary = select.closest('.config-layout')?.querySelector(':scope > .order-summary') || document.querySelector('.order-summary');
            if (!summary || summary.dataset.lnRegionSummary) { return; }
            summary.dataset.lnRegionSummary = '1';
            stripSummaryCode();
            new MutationObserver(function () { stripSummaryCode(); }).observe(summary, {childList: true, subtree: true, characterData: true});
        }
        watchSummary();

        var search = root.querySelector('[data-ln-rm-search]');
        var searchLabel = root.querySelector('[data-ln-rm-search-label]');
        var list = root.querySelector('[data-ln-rm-list]');
        var clearBtn = root.querySelector('[data-ln-rm-clear]');
        var countEl = root.querySelector('[data-ln-rm-count]');
        var emptyEl = root.querySelector('[data-ln-rm-empty]');
        var offmapEl = root.querySelector('[data-ln-rm-offmap]');
        var liveEl = root.querySelector('[data-ln-rm-live]');
        var map = root.querySelector('[data-ln-rm-map]');
        var markersEl = root.querySelector('[data-ln-rm-markers]');
        var menu = root.querySelector('[data-ln-rm-menu]');
        var zoomInBtn = root.querySelector('[data-ln-rm-zoom-in]');
        var zoomOutBtn = root.querySelector('[data-ln-rm-zoom-out]');
        var zoomResetBtn = root.querySelector('[data-ln-rm-zoom-reset]');
        var selectedLabelEl = root.querySelector('[data-ln-rm-selected-label]');
        var selectedPriceEl = root.querySelector('[data-ln-rm-selected-price]');
        var selectedNoteEl = root.querySelector('[data-ln-rm-selected-note]');
        var totalEl = root.querySelector('[data-ln-rm-total]');

        search.id = 'ln-rm-search-' + uid;
        list.id = 'ln-rm-list-' + uid;
        searchLabel.setAttribute('for', search.id);
        search.setAttribute('aria-controls', list.id);

        var view = { x: 0, y: 0, w: 1000, h: 400 };
        var zoom = 1;
        var query = '';
        var visible = options.slice();
        var activeIndex = -1;
        var openMenuState = null;
        var dragState = null;
        var resizeRaf = 0;

        function priceFor(option) {
            var text = (option.option.textContent || '').trim();
            var match = text.match(/\(\+[^)]*\)\s*$/);
            return match ? match[0].trim() : '';
        }
        function currentSelection() {
            for (var i = 0; i < options.length; i += 1) {
                if (String(options[i].option.value) === String(select.value)) { return options[i]; }
            }
            return null;
        }
        function optionSubtitle(option) {
            var parts = [];
            if (option.meta) {
                if (option.meta.area) { parts.push(option.meta.area); }
                if (option.meta.country) { parts.push(option.meta.country); }
            } else {
                parts.push('Not shown on map');
            }
            var price = priceFor(option);
            if (price) { parts.push(price); }
            return parts.join(' \u00b7 ');
        }
        function announce(message) {
            liveEl.textContent = '';
            window.setTimeout(function () { liveEl.textContent = message; }, 30);
        }
        function scrollActiveIntoView() {
            var items = list.querySelectorAll('[data-ln-rm-option]');
            var item = items[activeIndex];
            if (!item) { return; }
            var box = list.getBoundingClientRect();
            var rect = item.getBoundingClientRect();
            if (rect.top < box.top) { list.scrollTop -= box.top - rect.top + 4; }
            else if (rect.bottom > box.bottom) { list.scrollTop += rect.bottom - box.bottom + 4; }
        }
        function syncActive() {
            var items = list.querySelectorAll('[data-ln-rm-option]');
            Array.prototype.forEach.call(items, function (item, index) {
                item.classList.toggle('is-active', index === activeIndex);
            });
            if (activeIndex >= 0 && items[activeIndex]) {
                search.setAttribute('aria-activedescendant', items[activeIndex].id);
            } else {
                search.removeAttribute('aria-activedescendant');
            }
        }

        function renderList() {
            var spoken = normalize(query);
            var tokens = spoken ? spoken.split(' ') : [];
            visible = options.filter(function (option) {
                if (!tokens.length) { return true; }
                for (var i = 0; i < tokens.length; i += 1) {
                    if (option.haystack.indexOf(tokens[i]) === -1) { return false; }
                }
                return true;
            });
            var selected = currentSelection();
            list.textContent = '';
            activeIndex = -1;
            search.removeAttribute('aria-activedescendant');
            visible.forEach(function (option, index) {
                var button = el('button', 'ln-rm-option');
                button.type = 'button';
                button.tabIndex = -1;
                button.id = list.id + '-opt-' + index;
                button.setAttribute('role', 'option');
                button.setAttribute('data-ln-rm-option', '');
                button.setAttribute('data-value', option.value);
                button.setAttribute('data-label', option.base || option.label);
                var on = selected && String(selected.value) === String(option.value);
                button.setAttribute('aria-selected', on ? 'true' : 'false');
                var main = el('span', 'ln-rm-opt-main');
                main.appendChild(el('span', 'ln-rm-opt-name', option.base || option.label));
                var sub = el('span', 'ln-rm-opt-sub', optionSubtitle(option));
                main.appendChild(sub);
                var side = el('span', 'ln-rm-opt-side');
                var check = el('span', 'ln-rm-opt-check', '\u2713');
                check.setAttribute('aria-hidden', 'true');
                side.appendChild(check);
                button.appendChild(main);
                button.appendChild(side);
                button.addEventListener('click', function () { choose(option, false); });
                button._option = option;
                list.appendChild(button);
            });
            var label = options.length === 1 ? 'location' : 'locations';
            countEl.textContent = tokens.length
                ? visible.length + ' of ' + options.length + ' ' + label
                : options.length + ' ' + label;
            emptyEl.hidden = visible.length !== 0;
            clearBtn.hidden = !query;
            search.setAttribute('aria-expanded', visible.length ? 'true' : 'false');
            var offmap = options.filter(function (option) { return !option.meta; });
            offmapEl.hidden = offmap.length === 0;
            if (offmap.length) {
                offmapEl.textContent = offmap.length + (offmap.length === 1 ? ' location is' : ' locations are')
                    + ' not shown on the map \u2014 choose ' + (offmap.length === 1 ? 'it' : 'them') + ' from the list.';
            }
            totalEl.textContent = options.length + ' ' + label;
            syncActive();
            renderMarkers();
        }

        function clusterThreshold() {
            // Keep marker centres at least 22 CSS pixels apart so 28px hit
            // targets never sit on top of one another. Expressed in viewBox
            // units (which change with zoom) so the spacing stays constant.
            var width = map.clientWidth || 640;
            return 22 * view.w / width;
        }
        function buildClusters(items) {
            var threshold = clusterThreshold();
            var clusters = [];
            items.forEach(function (option) {
                if (!option.meta) { return; }
                clusters.push({ x: option.x, y: option.y, options: [option] });
            });
            // Agglomerative nearest-pair merging: stopping only when every top
            // level cluster is farther apart than the threshold prevents two
            // overlapping markers left behind by greedy centroid drift.
            while (clusters.length > 1) {
                var bestA = -1;
                var bestB = -1;
                var bestDistance = Infinity;
                for (var i = 0; i < clusters.length; i += 1) {
                    for (var j = i + 1; j < clusters.length; j += 1) {
                        var distance = Math.hypot(clusters[i].x - clusters[j].x, clusters[i].y - clusters[j].y);
                        if (distance <= threshold && distance < bestDistance - 1e-9) {
                            bestDistance = distance;
                            bestA = i;
                            bestB = j;
                        }
                    }
                }
                if (bestA < 0) { break; }
                var a = clusters[bestA];
                var b = clusters[bestB];
                var ca = a.options.length;
                var cb = b.options.length;
                var total = ca + cb;
                a.x = (a.x * ca + b.x * cb) / total;
                a.y = (a.y * ca + b.y * cb) / total;
                a.options = a.options.concat(b.options);
                clusters.splice(bestB, 1);
            }
            return clusters;
        }
        function uniqueMetros(cluster) {
            var metros = [];
            cluster.options.forEach(function (option) {
                var metro = option.meta ? option.meta.metro : '';
                if (metro && metros.indexOf(metro) === -1) { metros.push(metro); }
            });
            return metros;
        }
        function clusterLabel(cluster) {
            var count = cluster.options.length;
            if (count === 1) {
                var single = cluster.options[0];
                return single.base || single.label;
            }
            // Just the count: the map position already shows the area, and
            // naming a continent reads oddly for clustered metros.
            return count + ' locations';
        }
        function clusterAria(cluster) {
            if (cluster.options.length === 1) {
                var single = cluster.options[0];
                return (single.base || single.label) + '. Select this region.';
            }
            var names = cluster.options.map(function (option) {
                return option.base || option.label;
            });
            return cluster.options.length + ' locations grouped here: ' + names.join('; ') + '. Open to choose one.';
        }
        function placeMarker(marker) {
            var left = (marker._x - view.x) / view.w * 100;
            var top = (marker._y - view.y) / view.h * 100;
            if (left < -1 || left > 101 || top < -1 || top > 101) {
                marker.style.display = 'none';
                return;
            }
            marker.style.display = '';
            marker.style.left = left.toFixed(3) + '%';
            marker.style.top = top.toFixed(3) + '%';
            var side = [];
            if (left > 84) { side.push('e'); } else if (left < 16) { side.push('w'); }
            var topPx = map.clientHeight ? top / 100 * map.clientHeight : 0;
            if (top < 17 || (map.clientHeight && topPx < 42)) { side.push('n'); }
            if (side.length) { marker.setAttribute('data-side', side.join(' ')); } else { marker.removeAttribute('data-side'); }
        }
        function positionAllMarkers() {
            Array.prototype.forEach.call(markersEl.children, placeMarker);
        }
        function renderMarkers() {
            closeMenu(false);
            markersEl.textContent = '';
            var groups = buildClusters(visible);
            var selected = currentSelection();
            groups.forEach(function (cluster) {
                var count = cluster.options.length;
                var button = el('button', 'ln-rm-marker' + (count > 1 ? ' ln-rm-marker--cluster' : ''));
                button.type = 'button';
                button.setAttribute('data-ln-rm-marker', '');
                button.setAttribute('data-ln-rm-values', cluster.options.map(function (option) { return option.value; }).join(' '));
                var selectedHere = selected && cluster.options.some(function (option) {
                    return String(option.value) === String(selected.value);
                });
                button.setAttribute('data-selected', selectedHere ? 'true' : 'false');
                var labelText = clusterLabel(cluster);
                button.appendChild(el('span', 'ln-rm-marker-core', count > 1 ? String(count) : ''));
                button.appendChild(el('span', 'ln-rm-marker-label', labelText));
                if (count === 1) {
                    var option = cluster.options[0];
                    button.setAttribute('aria-label', option.base || option.label);
                    button.setAttribute('aria-pressed', selectedHere ? 'true' : 'false');
                    button.addEventListener('click', function () { choose(option, true); });
                } else {
                    button.setAttribute('aria-label', clusterAria(cluster));
                    button.setAttribute('aria-haspopup', 'menu');
                    button.setAttribute('aria-expanded', 'false');
                    button._cluster = cluster;
                    button.addEventListener('click', function (event) {
                        event.stopPropagation();
                        if (openMenuState && openMenuState.marker === button) {
                            closeMenu(false);
                        } else {
                            openMenu(cluster, button);
                        }
                    });
                }
                button._x = cluster.x;
                button._y = cluster.y;
                placeMarker(button);
                markersEl.appendChild(button);
            });
            updateZoomUi();
        }

        function closeMenu(returnFocus) {
            if (!openMenuState) {
                if (!menu.hidden) { menu.hidden = true; menu.textContent = ''; }
                return;
            }
            var marker = openMenuState.marker;
            openMenuState = null;
            if (marker && marker.setAttribute) { marker.setAttribute('aria-expanded', 'false'); }
            menu.hidden = true;
            menu.textContent = '';
            if (returnFocus && marker && marker.isConnected) {
                marker.focus({ preventScroll: true });
            }
        }
        function openMenu(cluster, marker) {
            closeMenu(false);
            menu.textContent = '';
            var metros = uniqueMetros(cluster);
            var title = metros.length === 1
                ? metros[0] + ' \u00b7 ' + cluster.options.length + ' locations'
                : cluster.options.length + ' locations in this area';
            menu.appendChild(el('div', 'ln-rm-menu-head', title));
            var selected = currentSelection();
            var checkedItem = null;
            cluster.options.forEach(function (option) {
                var item = el('button', 'ln-rm-menu-item');
                item.type = 'button';
                item.setAttribute('role', 'menuitemradio');
                item.setAttribute('data-ln-rm-menu-option', '');
                item.setAttribute('data-value', option.value);
                item.setAttribute('data-label', option.base || option.label);
                var on = selected && String(selected.value) === String(option.value);
                item.setAttribute('aria-checked', on ? 'true' : 'false');
                var main = el('span', 'ln-rm-menu-main');
                main.appendChild(el('span', 'ln-rm-menu-name', option.base || option.label));
                var sub = [];
                if (option.meta) {
                    if (option.meta.metro && normalize(option.meta.metro) !== normalize((option.base || '').split(',')[0])) {
                        sub.push(option.meta.metro);
                    }
                    if (option.meta.country) { sub.push(option.meta.country); }
                    sub.push(option.meta.area);
                } else {
                    sub.push('Not shown on map');
                }
                var price = priceFor(option);
                if (price) { sub.push(price); }
                main.appendChild(el('span', 'ln-rm-menu-sub', sub.join(' \u00b7 ')));
                item.appendChild(main);
                var side = el('span', 'ln-rm-menu-side');
                var check = el('span', 'ln-rm-menu-check', '\u2713');
                check.setAttribute('aria-hidden', 'true');
                side.appendChild(check);
                item.appendChild(side);
                item.addEventListener('click', function () { choose(option, true); });
                menu.appendChild(item);
                if (on && !checkedItem) { checkedItem = item; }
            });
            menu.hidden = false;
            var mapRect = map.getBoundingClientRect();
            menu.style.maxHeight = Math.max(80, mapRect.height - 16) + 'px';
            var markerRect = marker.getBoundingClientRect();
            var anchorX = markerRect.left + markerRect.width / 2 - mapRect.left;
            var anchorY = markerRect.top + markerRect.height / 2 - mapRect.top;
            var menuWidth = menu.offsetWidth;
            var menuHeight = menu.offsetHeight;
            var left = clamp(anchorX - menuWidth / 2, 8, Math.max(8, mapRect.width - menuWidth - 8));
            var top = anchorY - menuHeight - 14;
            if (top < 8) { top = anchorY + 14; }
            top = clamp(top, 8, Math.max(8, mapRect.height - menuHeight - 8));
            menu.style.left = Math.round(left) + 'px';
            menu.style.top = Math.round(top) + 'px';
            marker.setAttribute('aria-expanded', 'true');
            openMenuState = { marker: marker, cluster: cluster };
            var focusTarget = checkedItem || menu.querySelector('[data-ln-rm-menu-option]');
            if (focusTarget) {
                focusTarget.focus({ preventScroll: true });
                if (checkedItem) {
                    var itemTop = checkedItem.offsetTop;
                    var itemBottom = itemTop + checkedItem.offsetHeight;
                    if (itemTop < menu.scrollTop) { menu.scrollTop = itemTop; }
                    else if (itemBottom > menu.scrollTop + menu.clientHeight) { menu.scrollTop = itemBottom - menu.clientHeight; }
                }
            }
        }

        function updateZoomUi() {
            zoomInBtn.disabled = zoom >= 5.999;
            zoomOutBtn.disabled = zoom <= 1.001;
            zoomResetBtn.hidden = zoom <= 1.001;
            if (zoom > 1.001) { map.setAttribute('data-zoomed', 'true'); }
            else { map.removeAttribute('data-zoomed'); }
        }
        function applyView() {
            svg.setAttribute('viewBox', [
                view.x.toFixed(2), view.y.toFixed(2), view.w.toFixed(2), view.h.toFixed(2)
            ].join(' '));
            positionAllMarkers();
            updateZoomUi();
        }
        function setZoom(next, anchor) {
            next = clamp(next, 1, 6);
            if (Math.abs(next - zoom) < 0.001) { return; }
            var old = view;
            var centerX = anchor ? anchor.x : old.x + old.w / 2;
            var centerY = anchor ? anchor.y : old.y + old.h / 2;
            var fx = (centerX - old.x) / old.w;
            var fy = (centerY - old.y) / old.h;
            var nw = 1000 / next;
            var nh = 400 / next;
            zoom = next;
            view = {
                x: clamp(centerX - fx * nw, 0, 1000 - nw),
                y: clamp(centerY - fy * nh, 0, 400 - nh),
                w: nw, h: nh
            };
            applyView();
            renderMarkers();
        }
        function mapPoint(event) {
            var rect = map.getBoundingClientRect();
            if (!rect.width || !rect.height) { return { x: 500, y: 200 }; }
            return {
                x: view.x + (event.clientX - rect.left) / rect.width * view.w,
                y: view.y + (event.clientY - rect.top) / rect.height * view.h
            };
        }

        function handleSearchKey(event) {
            var key = event.key;
            if (key === 'Enter') {
                event.preventDefault();
                event.stopPropagation();
                if (visible.length) {
                    if (activeIndex < 0 && normalize(query)) { activeIndex = 0; }
                    if (activeIndex >= 0 && activeIndex < visible.length) {
                        syncActive();
                        choose(visible[activeIndex], false);
                    }
                }
                return;
            }
            if (key === 'Escape') {
                event.stopPropagation();
                if (query) {
                    event.preventDefault();
                    search.value = '';
                    query = '';
                    renderList();
                } else {
                    closeMenu(false);
                    search.blur();
                }
                return;
            }
            if (key === 'ArrowDown' || key === 'ArrowUp' || key === 'Home' || key === 'End') {
                if (!visible.length) { return; }
                if (key === 'Home' && activeIndex < 0) { return; }
                event.preventDefault();
                event.stopPropagation();
                if (key === 'ArrowDown') {
                    activeIndex = activeIndex < 0 ? 0 : Math.min(visible.length - 1, activeIndex + 1);
                } else if (key === 'ArrowUp') {
                    activeIndex = activeIndex < 0 ? visible.length - 1 : Math.max(0, activeIndex - 1);
                } else if (key === 'Home') {
                    activeIndex = 0;
                } else {
                    activeIndex = visible.length - 1;
                }
                syncActive();
                scrollActiveIntoView();
            }
        }

        function refreshSelection(quiet) {
            closeMenu(false);
            var selected = currentSelection();
            selectedLabelEl.textContent = selected ? (selected.base || selected.label) : 'Choose a location';
            var price = selected ? priceFor(selected) : '';
            selectedPriceEl.textContent = price;
            selectedPriceEl.hidden = !price;
            var note = '';
            if (!selected) { note = 'Pick a marker on the map or search below.'; }
            else if (!selected.meta) { note = 'Not shown on the map \u2014 choose from the list.'; }
            selectedNoteEl.textContent = note;
            selectedNoteEl.hidden = !note;
            Array.prototype.forEach.call(list.querySelectorAll('[data-ln-rm-option]'), function (item) {
                var option = item._option;
                if (!option) { return; }
                var on = selected && String(selected.value) === String(option.value);
                item.setAttribute('aria-selected', on ? 'true' : 'false');
                var sub = item.querySelector('.ln-rm-opt-sub');
                if (sub) { sub.textContent = optionSubtitle(option); }
            });
            renderMarkers();
            if (selected && !quiet) {
                announce('Selected ' + (selected.base || selected.label)
                    + (price ? ' ' + price : ''));
            }
        }

        function focusSelectedMarker(option) {
            if (!option) { return; }
            var markers = markersEl.querySelectorAll('.ln-rm-marker');
            for (var i = 0; i < markers.length; i += 1) {
                if (markers[i].style.display === 'none') { continue; }
                var values = (markers[i].getAttribute('data-ln-rm-values') || '').split(' ');
                if (values.indexOf(String(option.value)) !== -1) {
                    markers[i].focus({ preventScroll: true });
                    return;
                }
            }
        }

        function choose(option, fromMap) {
            if (!option) { return; }
            closeMenu(false);
            var changed = String(select.value) !== String(option.value);
            if (changed) {
                select.value = option.value;
                select.dispatchEvent(new Event('change', { bubbles: true }));
            } else {
                refreshSelection(false);
            }
            if (fromMap) { focusSelectedMarker(option); }
        }

        search.addEventListener('input', function () {
            query = search.value || '';
            renderList();
        });
        clearBtn.addEventListener('click', function () {
            search.value = '';
            query = '';
            renderList();
            search.focus({ preventScroll: true });
        });
        search.addEventListener('keydown', handleSearchKey);
        list.addEventListener('keydown', function (event) {
            var target = event.target.closest('[data-ln-rm-option]');
            if (!target) { return; }
            var items = Array.prototype.slice.call(list.querySelectorAll('[data-ln-rm-option]'));
            var index = items.indexOf(target);
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                event.stopPropagation();
                var next = event.key === 'ArrowDown'
                    ? Math.min(items.length - 1, index + 1)
                    : Math.max(0, index - 1);
                activeIndex = next;
                syncActive();
                scrollActiveIntoView();
                if (items[next]) { items[next].focus({ preventScroll: true }); }
            } else if (event.key === 'Escape') {
                event.preventDefault();
                closeMenu(false);
                search.focus({ preventScroll: true });
            }
        });
        menu.addEventListener('keydown', function (event) {
            var items = Array.prototype.slice.call(menu.querySelectorAll('[data-ln-rm-menu-option]'));
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                closeMenu(true);
                return;
            }
            if (event.key === 'Tab') {
                closeMenu(false);
                return;
            }
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp' || event.key === 'Home' || event.key === 'End') {
                if (!items.length) { return; }
                event.preventDefault();
                event.stopPropagation();
                var index = items.indexOf(document.activeElement);
                if (event.key === 'Home') { index = 0; }
                else if (event.key === 'End') { index = items.length - 1; }
                else if (event.key === 'ArrowDown') { index = (index + 1) % items.length; }
                else { index = (index - 1 + items.length) % items.length; }
                if (items[index]) { items[index].focus({ preventScroll: true }); }
            }
        });
        document.addEventListener('pointerdown', function (event) {
            if (!openMenuState || !(event.target instanceof Element)) { return; }
            if (event.target.closest('[data-ln-rm-menu]')) { return; }
            if (event.target.closest('[data-ln-rm-marker]') === openMenuState.marker) { return; }
            closeMenu(false);
        }, true);

        zoomInBtn.addEventListener('click', function () { setZoom(zoom * 1.8); });
        zoomOutBtn.addEventListener('click', function () { setZoom(zoom / 1.8); });
        zoomResetBtn.addEventListener('click', function () { setZoom(1); });
        map.addEventListener('pointerdown', function (event) {
            if (event.button !== 0 || view.w >= 999.9) { return; }
            if (event.target.closest('button, .ln-rm-menu')) { return; }
            closeMenu(false);
            dragState = { id: event.pointerId, sx: event.clientX, sy: event.clientY, vx: view.x, vy: view.y };
            map.classList.add('is-dragging');
            try { map.setPointerCapture(event.pointerId); } catch (error) { /* older browsers */ }
            event.preventDefault();
        });
        map.addEventListener('pointermove', function (event) {
            if (!dragState || event.pointerId !== dragState.id) { return; }
            var rect = map.getBoundingClientRect();
            if (!rect.width || !rect.height) { return; }
            var dx = (event.clientX - dragState.sx) / rect.width * view.w;
            var dy = (event.clientY - dragState.sy) / rect.height * view.h;
            view.x = clamp(dragState.vx - dx, 0, 1000 - view.w);
            view.y = clamp(dragState.vy - dy, 0, 400 - view.h);
            applyView();
        });
        function endDrag(event) {
            if (!dragState || (event && event.pointerId !== dragState.id)) { return; }
            dragState = null;
            map.classList.remove('is-dragging');
        }
        map.addEventListener('pointerup', endDrag);
        map.addEventListener('pointercancel', endDrag);
        map.addEventListener('dblclick', function (event) {
            if (event.target.closest('button, .ln-rm-menu')) { return; }
            event.preventDefault();
            setZoom(zoom * 1.8, mapPoint(event));
        });
        select.addEventListener('change', function () { refreshSelection(false); });
        document.addEventListener('change', function (event) {
            if (event.target && event.target.matches && event.target.matches('input[name="billing_cycle"]')) {
                window.setTimeout(function () { refreshSelection(true); }, 0);
            }
        });
        function onResize() {
            if (dragState) { return; }
            resizeRaf = 0;
            renderMarkers();
        }
        if (window.ResizeObserver) {
            var observer = new ResizeObserver(function () {
                if (resizeRaf) { return; }
                resizeRaf = window.requestAnimationFrame(onResize);
            });
            observer.observe(map);
        } else {
            window.addEventListener('resize', onResize);
        }

        select.parentNode.insertBefore(fragment, select.nextSibling);
        select.classList.add('ln-rm-native');
        select.tabIndex = -1;
        select.setAttribute('aria-hidden', 'true');
        applyView();
        renderList();
        refreshSelection(true);
    }

    function boot() {
        Array.prototype.forEach.call(document.querySelectorAll('select.config-option[data-name="Region"]'), mount);
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { window.setTimeout(boot, 0); });
    } else {
        window.setTimeout(boot, 0);
    }
})();
</script>

