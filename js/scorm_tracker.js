// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * SCORM 1.2 tracker for the eXeLearning player (single source of truth).
 *
 * This module is the grade-critical client side of the activity. view.php reads
 * this file and injects it inline (NOT as an AMD module) so window.API exists
 * synchronously before the package iframe's pipwerks findAPI() runs — an async
 * AMD load would race the SCO and break grading. The same file is unit-tested
 * with Vitest (tests/js/scorm_tracker.test.js); the parsing logic mirrors the
 * PHP parser \mod_exelearning\local\track::parse_suspend_data so both stay aligned.
 *
 * It is exposed two ways from a single body: window.exeScormTracker for the
 * browser bootstrap, and module.exports for the test runner.
 *
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
(function () {
    'use strict';

    /**
     * Header of the versioned cmi.suspend_data payload written by eXeLearning's
     * SCORM 1.2 runtime (public/app/common/scorm/scorm12/exe-scorm12-activities.js).
     */
    var EXE12_PREFIX = 'exe12/';
    /** Highest payload version this parser understands. */
    var EXE12_MAX_VERSION = 1;
    var EXE12_RECORD_SEPARATOR = '|';
    var EXE12_FIELD_SEPARATOR = ';';
    /** Bit 1 of a record's flag field: the activity counts towards the score. */
    var EXE12_FLAG_EVALUABLE = 1;
    /** CMI keys that carry a result: writing one commits, and starts the attempt. */
    var SCORE_KEYS = ['cmi.suspend_data', 'cmi.core.score.raw', 'cmi.core.lesson_status',
        'cmi.score.raw', 'cmi.completion_status', 'cmi.success_status'];
    /** Elements that take focus away from the package page into a nested document. */
    var EMBED_TAGS = ['IFRAME', 'OBJECT', 'EMBED'];
    // How many times a commit the server did not record is sent again by itself, and
    // how long after the failure each time (ms).
    var RETRIES = 3;
    var RETRY_DELAY = 5000;
    // How long an asynchronous commit may wait for its answer before it is taken as
    // failed (ms): one that never answers would otherwise not be sent again before the
    // page is left.
    var REQUEST_TIMEOUT = 30000;
    // Bytes a request kept alive after the page is gone may carry. Browsers refuse more
    // than 64 KiB, counted over every such request still pending: a body over this limit
    // is not even tried, and one refused under it is sent synchronously instead.
    var KEEPALIVE_LIMIT = 60 * 1024;

    /**
     * Size of a string once sent as UTF-8.
     *
     * @param {string} text The text.
     * @returns {number} Bytes, or an upper bound where TextEncoder is missing.
     */
    function byteLength(text) {
        return typeof TextEncoder === 'function' ? new TextEncoder().encode(text).length : text.length * 3;
    }

    /**
     * Coerce a payload field to a finite number.
     *
     * An empty string is treated as absent (the producer writes "" for "no score
     * yet"), so callers can distinguish it from a real 0 by passing a null fallback.
     *
     * @param {*} value Raw field.
     * @param {number|null} fallback Value to use when not numeric.
     * @returns {number|null} Finite number or the fallback.
     */
    function toNumber(value, fallback) {
        if (value === '' || value === null || value === undefined) { return fallback; }
        var parsed = Number(value);
        return isFinite(parsed) ? parsed : fallback;
    }

    /**
     * Decode one record of the versioned `exe12/` payload.
     *
     * Layout (see encodeRecord() in exe-scorm12-activities.js), fields separated by ';':
     *   [0] encodeURIComponent(activity id) — the .idevice_node id, i.e. our objectid
     *   [1] flags bitmask (1 evaluable, 2 completionRequired, 4 completed)
     *   [2] answered  [3] total  [4] score  [5] weight  [6] minimumScore  [7] maximumScore
     *
     * The score is field [4] and is NEVER derived from answered/total: a real record
     * reads `ide-a;7;0;4;100;25;0;100` — answered 0 of 4, score 100 — because an
     * iDevice may report a score without reporting question counters.
     *
     * Skipped, each on purpose:
     *  - three-field records: those are migrated-but-unclaimed legacy entries
     *    (`position;score;weight`) riding along in the payload. They carry a page
     *    position instead of a stable id, and "unclaimed" means no live iDevice on
     *    this page owns them, so attributing them to whatever occupies that slot is
     *    exactly the contamination captureItemScores() exists to prevent;
     *  - records with no evaluable flag: the producer excludes them from
     *    cmi.core.score.raw, so they must not reach a gradebook column either;
     *  - records whose score field is empty: the activity has not produced a result
     *    yet, which is not the same as scoring 0.
     *
     * @param {string} text Encoded record.
     * @returns {Object|null} {title, scorepct, weighted, objectid} or null when unusable.
     */
    function decodeExe12Record(text) {
        var fields = String(text).split(EXE12_FIELD_SEPARATOR);
        if (fields.length < 6) { return null; }
        var id;
        try { id = decodeURIComponent(fields[0]); } catch (e) { return null; }
        if (!id) { return null; }
        var flags = toNumber(fields[1], null);
        if (flags === null) { return null; }
        /* eslint-disable no-bitwise */
        if ((flags & EXE12_FLAG_EVALUABLE) === 0) { return null; }
        /* eslint-enable no-bitwise */
        var score = toNumber(fields[4], null);
        if (score === null) { return null; }
        var weight = toNumber(fields[5], 1);
        var min = toNumber(fields[6], 0);
        var max = toNumber(fields[7], 100);
        // A degenerate range cannot normalise a score; fall back to a 100-wide window,
        // exactly like the producer's normalize().
        if (!(max > min)) { max = min + 100; }
        return {
            // The versioned format drops titles (they are the largest field in a
            // 4096-character element and aggregation never needed them).
            title: '',
            scorepct: Math.max(0, Math.min(100, ((score - min) / (max - min)) * 100)),
            weighted: (weight !== null && weight > 0) ? weight : 1,
            objectid: id
        };
    }

    /**
     * Parse the versioned `exe12/{version}` cmi.suspend_data payload.
     *
     * Version handling is deliberately strict: an unreadable version tag, or one
     * newer than EXE12_MAX_VERSION, yields an EMPTY map instead of a best-effort
     * parse. A future revision may reorder or repurpose fields, and a silently
     * misparsed field would publish a wrong grade — worse than publishing none, which
     * merely leaves the item ungraded and visibly missing.
     *
     * @param {string} payload Raw suspend_data value, already known to start with the header.
     * @returns {Object} Map of objectid to {title, scorepct, weighted, objectid}.
     */
    function parseExe12(payload) {
        var out = {};
        var body = payload.slice(EXE12_PREFIX.length);
        var sep = body.indexOf(EXE12_RECORD_SEPARATOR);
        var version = toNumber(sep === -1 ? body : body.slice(0, sep), null);
        if (version === null || version < 1 || version > EXE12_MAX_VERSION) { return out; }
        var records = sep === -1 ? [] : body.slice(sep + 1).split(EXE12_RECORD_SEPARATOR);
        for (var i = 0; i < records.length; i++) {
            var entry = decodeExe12Record(records[i]);
            if (entry) { out[entry.objectid] = entry; }
        }
        return out;
    }

    /**
     * Parse the legacy (unversioned) cmi.suspend_data, entries separated by ".\t":
     *   {N}. "{title}"; {scoreLabel}: {S}%; {weightLabel}: {W}%[; {label}: {n}]
     * The score/weight numbers accept a comma decimal separator (es_ES/fr_FR/de_DE
     * "60,5%"); it is normalised to a dot before parseFloat. The score percentage is
     * clamped to 0–100. Malformed lines are skipped.
     *
     * Trailing "; {label}: {n}" groups are accepted and ignored: a writer that appends
     * a labelled per-iDevice field after the weight (exelearning #2322 adds
     * "; Estado: <0|1|2>") must not make the record vanish from the gradebook. The
     * group is not captured — nothing here reads it — and it has to be a labelled
     * number, so a truncated or garbled line is still skipped.
     *
     * N is the PAGE-LOCAL DOM index of the iDevice, so it collides across pages and
     * the entry cannot name its own owner — hence no `objectid` on these entries.
     *
     * @param {string} s Raw cmi.suspend_data value.
     * @returns {Object} Map of page-local index N (int) to {title, scorepct, weighted}.
     */
    function parseLegacySuspend(s) {
        var out = {};
        var re = /^(\d+)\.\s"([^"]*)";\s[^:]+:\s([\d.,]+)%;\s[^:]+:\s([\d.,]+)%(?:;\s[^:;]+:\s[\d.,]+%?)*\.?$/;
        var parts = String(s).split(/\.\t/);
        for (var i = 0; i < parts.length; i++) {
            var line = parts[i].replace(/^\s+|\s+$/g, '');
            if (!line) { continue; }
            var m = line.match(re);
            if (m) {
                out[parseInt(m[1], 10)] = {
                    title: m[2],
                    scorepct: Math.max(0, Math.min(100, parseFloat(m[3].replace(',', '.')))),
                    weighted: parseFloat(m[4].replace(',', '.'))
                };
            }
        }
        return out;
    }

    /**
     * Parse cmi.suspend_data, mirroring \mod_exelearning\local\track::parse_suspend_data.
     *
     * Two producer formats reach this shim and the header selects the parser; nothing
     * downstream re-sniffs the payload:
     *
     *  - the VERSIONED payload `exe12/1|{record}|{record}…` written by eXeLearning's
     *    SCORM 1.2 runtime (core PR #2209 onwards). Every record names its own
     *    activity id, so entries come back keyed by that stable objectid;
     *  - the LEGACY unversioned lines written by every earlier release, keyed by the
     *    page-local DOM index N, which the producer reuses on every page (DEC-5-01).
     *
     * One representation serves both: every value carries title, scorepct and
     * weighted, plus an `objectid` key on — and only on — an entry that knows its own
     * identity. Callers branch on that key, never on the raw string.
     *
     * @param {string} s Raw cmi.suspend_data value.
     * @returns {Object} Map of objectid (versioned) or page-local N (legacy) to
     *          {title, scorepct, weighted[, objectid]}.
     */
    function parseSuspend(s) {
        if (!s) { return {}; }
        var text = String(s);
        return text.indexOf(EXE12_PREFIX) === 0 ? parseExe12(text) : parseLegacySuspend(text);
    }

    /**
     * Map page-local index N (1-based) to the iDevice objectid, read live from the
     * currently loaded scoring document. Reproduces eXeLearning's own
     * $('.idevice_node').index(el)+1 ordering, so N resolves to the right objectid
     * (the .idevice_node element id, equal to <odeIdeviceId> and to our
     * exelearning_grade_item.objectid). This is the multi-page collision fix
     * (DEC-5-01 / RIE-007).
     *
     * Only the legacy format needs this: a versioned `exe12/` record carries its
     * objectid already.
     *
     * @param {Document|null} doc The iframe's content document (null if unavailable).
     * @returns {Object|null} Map of N (int) to objectid, or null when nothing resolves.
     */
    function resolveObjectMap(doc) {
        try {
            if (!doc) { return null; }
            var nodes = doc.querySelectorAll('.idevice_node');
            if (!nodes || !nodes.length) { return null; }
            var map = {};
            for (var i = 0; i < nodes.length; i++) {
                if (nodes[i].id) { map[i + 1] = nodes[i].id; }
            }
            return map;
        } catch (e) { return null; }
    }

    /**
     * True when a legacy entry is a stale copy of a score already banked for a
     * DIFFERENT iDevice that is not on the currently loaded page.
     *
     * The producer rewrites its WHOLE lmsData map on every score, so a suspend_data
     * write made on page 2 still carries the entries page 1 left in the slots page 2
     * now occupies. Those carried-over entries are byte-identical to what we already
     * banked for their real owner — same title, same score, same weight — and their
     * owner is, by construction, not on the loaded page. That triple is the signature
     * this looks for.
     *
     * @param {Object} entry    The legacy entry under consideration.
     * @param {string} oid      The objectid the current page's DOM maps its slot to.
     * @param {Object} baseline Everything banked so far, keyed by objectid.
     * @param {Object} onPage   Set of objectids the loaded page owns.
     * @returns {boolean} True when the entry belongs to an off-page iDevice.
     */
    function isCarriedOver(entry, oid, baseline, onPage) {
        for (var bid in baseline) {
            if (!baseline.hasOwnProperty(bid) || bid === oid || onPage[bid]) { continue; }
            var banked = baseline[bid];
            if (banked.title === entry.title
                    && banked.scorepct === entry.scorepct
                    && banked.weighted === entry.weighted) {
                return true;
            }
        }
        return false;
    }

    /**
     * From a fresh suspend_data parse, keep only the entries that changed (the iDevice
     * that just scored) and stamp them by stable objectid. Pure: callers own the
     * prev/itemScores state.
     *
     * VERSIONED (`exe12/`) entries carry their own objectid: they are matched against
     * the objectid-keyed baseline and nothing below applies — no DOM resolution, no
     * heuristics, no residual limits. Everything that follows exists solely because
     * the legacy format cannot name its owner.
     *
     * LEGACY entries name only a page-local slot N, which the producer reuses on every
     * page, and every write repeats the whole map — so the payload mixes the score
     * that just happened with stale entries from pages visited earlier. Two rules that
     * look reasonable each break one half of that:
     *
     *  - keying the change baseline by slot N drops a real grade: a page-2 iDevice
     *    whose slot already held a page-1 entry with the SAME score and weight
     *    compares equal and is never graded (trace synthetic-collided-slot-same-score);
     *  - keying it by objectid alone invents one: the stale page-1 entry resolves
     *    against page 2's DOM map, looks brand-new for that objectid and contaminates
     *    an iDevice the learner never touched (trace synthetic-stale-slot).
     *
     * The rule implemented here keeps the objectid-keyed baseline (so no grade is
     * lost) and adds an attribution test before trusting a slot resolution (so no
     * grade is invented). A legacy entry is attributed to the objectid its slot
     * resolves to unless an identical entry — same title, same score, same weight —
     * is already banked for a different objectid that the loaded page does NOT own,
     * in which case it is a carried-over copy and is ignored entirely: neither graded
     * nor banked under the wrong owner.
     *
     * Two consequences worth stating:
     *  - a slot with no live occupant (beyond the loaded page's node count, or an
     *    id-less node) never resolves at all, so it can never be attributed;
     *  - a single-page package is untouched by the attribution test, because every
     *    banked objectid is on the loaded page and the test can only ever fire
     *    against an off-page one.
     *
     * Residual limits, honestly:
     *  1. two iDevices on different pages that share a title AND score identically
     *     AND weigh the same are indistinguishable in this format; the later one is
     *     read as a carry-over and stays ungraded until its score changes. A real
     *     recorded trace shows repeated titles are common (four iDevices all called
     *     "Activity A"), so the score+weight half of the triple is load-bearing.
     *  2. a stale entry whose real owner was never banked — its page was scored
     *     before this LMS session began (a resumed attempt) — has nothing to match
     *     against and is still attributed to the current slot occupant.
     *  3. both disappear under `exe12/`, which is why the fix belongs in the legacy
     *     branch only and why nothing here should be generalised to the new format.
     *
     * @param {Object} newParsed  Result of parseSuspend (keyed by objectid or by N).
     * @param {Object} prevParsed Previous baseline (keyed by objectid).
     * @param {Object|null} domMap N -> objectid map (resolveObjectMap result); unused
     *          for versioned entries.
     * @returns {{delta: Object, prev: Object}} delta = objectid -> {scorepct, weighted, title}
     *          for the changed-and-attributable entries; prev = the next baseline, keyed
     *          by objectid, carrying forward entries for pages not currently loaded so
     *          returning to a page does not re-emit its unchanged scores.
     */
    function captureItemScores(newParsed, prevParsed, domMap) {
        var delta = {};
        var next = {};
        prevParsed = prevParsed || {};
        for (var seen in prevParsed) {
            if (prevParsed.hasOwnProperty(seen)) { next[seen] = prevParsed[seen]; }
        }
        // The objectids the loaded page owns; an entry can only be a carry-over from
        // a page that is NOT loaded.
        var onPage = {};
        if (domMap) {
            for (var slot in domMap) {
                if (domMap.hasOwnProperty(slot)) { onPage[domMap[slot]] = true; }
            }
        }
        for (var n in newParsed) {
            if (!newParsed.hasOwnProperty(n)) { continue; }
            // A VERSIONED (`exe12/`) entry names its own activity, so it needs no DOM
            // resolution and cannot collide: it is already keyed by the stable objectid.
            // Everything below exists only because the legacy format cannot name its
            // owner and reuses the page-local slot N across pages.
            var cur = newParsed[n];
            var oid = cur.objectid;
            if (!oid) {
                // Legacy: resolve the page-local slot, then check attribution.
                if (!domMap || !domMap[n]) { continue; }
                oid = domMap[n];
                if (isCarriedOver(cur, oid, prevParsed, onPage)) { continue; }
            }
            var before = prevParsed[oid];
            var entry = { scorepct: cur.scorepct, weighted: cur.weighted, title: cur.title };
            next[oid] = entry;
            if (!before || before.scorepct !== cur.scorepct || before.weighted !== cur.weighted) {
                delta[oid] = entry;
            }
        }
        return { delta: delta, prev: next };
    }

    /**
     * Serialize the track.php POST body.
     *
     * The sesskey travels here rather than in the endpoint's query string (SEC-04):
     * a URL parameter is recorded verbatim by web-server access logs, reverse proxies
     * and diagnostic tooling, while a POST body is not. track.php confirms it with an
     * explicit confirm_sesskey() after decoding.
     *
     * @param {number} cmid       Course module id.
     * @param {string} session    Per-page attempt token.
     * @param {Object} cmi        Buffered CMI key/value pairs.
     * @param {Object} itemscores objectid -> {scorepct, weighted, title}.
     * @param {string} sesskey    Moodle session key, validated server-side.
     * @param {string[]} [answered] Objectids the learner answered during this visit;
     *          when undefined the key is omitted and every scored iDevice is recorded.
     * @param {Object} [more] answeredat: objectid -> when that answer was given (ms);
     *          package: the package the viewer runs. Each is omitted when undefined.
     * @returns {string} JSON payload.
     */
    function buildPayload(cmid, session, cmi, itemscores, sesskey, answered, more) {
        more = more || {};
        return JSON.stringify({
            id: cmid,
            session: session,
            cmi: cmi,
            itemscores: itemscores,
            answered: answered,
            answeredat: more.answeredat,
            package: more.package,
            sesskey: sesskey,
        });
    }

    /**
     * Build the SCORM 1.2 window.API object and its supporting state machine.
     *
     * Dependencies are injectable so the buffering/autocommit/dirty-retry behaviour
     * can be unit-tested without a real DOM, XHR or timers:
     *   - cmid, trackurl, session: identity and endpoint.
     *   - getScoringDocument(): returns the iframe content document (default: reads
     *     #exelearningobject) for objectid resolution.
     *   - xhrFactory(): returns an XMLHttpRequest-like object (default: real XHR).
     *   - setTimeout / clearTimeout: timer functions (default: globals).
     *   - bindUnload: send what is still buffered when the page is left (default: true
     *     in a browser).
     *   - keepalive(url, body): sends a request the browser finishes after the page is
     *     gone and returns false when the browser refuses it (default:
     *     navigator.sendBeacon(), where the browser has it; null to do without).
     *   - awaitInteraction: hold every commit until the learner has interacted with an
     *     iDevice (default: true; see noteInteraction()).
     *   - cmi, itemscores: what the unfinished attempt this visit continues left behind
     *     (DEC-193-01): its CMI values and its results by objectid. Absent when the visit
     *     starts a new attempt.
     *   - contentbase, location: URL the package is served from and the package page the
     *     server remembers, for reportLocation(); without contentbase nothing is reported.
     *   - package: the package the viewer runs, sent back with every commit.
     *   - now(): the current time in milliseconds (default: Date.now).
     *
     * @param {Object} config
     * @returns {{api: Object, destroy: Function, noteInteraction: Function, reportLocation: Function}}
     *          api is window.API; destroy stops its timers, its pagehide listener and every
     *          later request; noteInteraction records a learner interaction;
     *          reportLocation records the package page the learner is on.
     */
    function createScormApi(config) {
        config = config || {};
        var cmid = config.cmid;
        var trackurl = config.trackurl;
        var session = config.session;
        // Sent in the POST body, never appended to trackurl (SEC-04).
        var sesskey = config.sesskey;
        var setTimeoutFn = config.setTimeout || (typeof setTimeout !== 'undefined' ? setTimeout : null);
        var clearTimeoutFn = config.clearTimeout || (typeof clearTimeout !== 'undefined' ? clearTimeout : null);
        var xhrFactory = config.xhrFactory || function () { return new XMLHttpRequest(); };
        var getScoringDocument = config.getScoringDocument || function () {
            var fr = (typeof document !== 'undefined') && document.getElementById('exelearningobject');
            return fr && fr.contentDocument;
        };
        var bindUnload = config.bindUnload !== false;
        var awaitInteraction = config.awaitInteraction !== false;
        // A beacon, unlike fetch() with keepalive, says at once whether the browser took
        // it: a body refused because other pending requests use up the quota can still
        // go another way.
        var keepalive = config.keepalive !== undefined ? config.keepalive
            : (typeof navigator !== 'undefined' && typeof navigator.sendBeacon === 'function'
                ? function (url, body) {
                    return navigator.sendBeacon(url, new Blob([body], { type: 'application/json' }));
                } : null);

        var errCode = '0', cmi = {}, dirty = false, autoTimer = null;
        // Counts the writes, to tell whether anything was written while a commit travelled.
        var writes = 0;
        // The asynchronous commit still travelling, and how many times one the server
        // did not record is still to be sent again by itself.
        var inflight = null, retries = RETRIES;
        // Set by destroy(): nothing more is sent, and answers still to come are ignored.
        var destroyed = false;
        var now = config.now || function () { return Date.now(); };

        // A visit that continues an unfinished attempt starts from the state that attempt
        // left behind (DEC-193-01). To the package runtime this is the same as coming back
        // to a page within one sitting: it reads cmi.suspend_data on LMSInitialize and
        // restores its results. Nothing is dirty yet, so nothing is sent until the
        // learner answers again.
        for (var stored in (config.cmi || {})) {
            if (config.cmi.hasOwnProperty(stored)) { cmi[stored] = String(config.cmi[stored]); }
        }
        // Everything banked so far from cmi.suspend_data, keyed by objectid (both
        // payload formats converge on it; see captureItemScores).
        var prevSuspend = {};
        var itemScores = {};    // objectid => { scorepct, weighted, title }.
        // The package's runtime seeds every gradable iDevice with a score of 0 as soon
        // as a page loads, and those writes are byte-identical to a real answer worth 0
        // (exelearning issue 2458). So the attempt starts only when a score is written
        // after the learner has interacted with an iDevice; until then nothing is sent,
        // and merely opening or reviewing the activity records no attempt.
        var started = !awaitInteraction;
        // The package page (document) the learner last interacted with. Each page
        // seeds its own iDevices on load, so only an interaction on the page whose
        // score is being written can start the attempt.
        var interactedDoc = null;
        // Package pages already listened to. Weak, so a visited page's document can be
        // garbage-collected once the iframe moves on.
        var watchedDocs = new WeakSet();
        // The objectid of the iDevice the learner last interacted with on interactedDoc.
        var lastIdevice = null;
        // The seeds of the iDevices the learner never answered stay in suspend_data
        // with 0, so the payload names the iDevices answered during this visit
        // (exelearning issue 2481) and only those get a per-iDevice result. answered
        // holds the iDevices a score write was attributed to; seeds holds each
        // iDevice's score when first captured, so a changed score counts too.
        var answered = {};
        var seeds = {};
        // When each iDevice's result was last captured. Every commit names all the
        // iDevices answered in this viewer, so one left open sends its earlier answers
        // again: the time lets the server keep a later one from another viewer.
        var answeredAt = {};
        // The iDevices whose results came from the server (see below).
        var heldIds = {};
        // The results a continued attempt already holds, as the server stored them
        // (DEC-193-01), banked exactly as if they had been captured earlier in this
        // sitting. They travel in the next commit, because the server recomputes the
        // overall from the full map; each is its iDevice's seed, so it counts as
        // answered again only when its score changes; and they are the baseline a
        // legacy payload needs to tell an entry earned on another page from an answer
        // on this one (see captureItemScores).
        for (var held in (config.itemscores || {})) {
            if (config.itemscores.hasOwnProperty(held)) {
                var banked = config.itemscores[held];
                itemScores[held] = { scorepct: banked.scorepct, weighted: banked.weighted, title: banked.title };
                prevSuspend[held] = itemScores[held];
                seeds[held] = banked.scorepct;
                heldIds[held] = true;
            }
        }

        // Record a learner interaction when it happened inside an iDevice. Navigation
        // and clicks elsewhere in the package do not answer anything.
        function noteInteraction(target) {
            var node = target && typeof target.closest === 'function' && target.closest('.idevice_node');
            if (node) {
                interactedDoc = target.ownerDocument;
                lastIdevice = node.id || null;
            }
        }

        // The objectids answered during this visit: those a score write was attributed
        // to, plus any whose captured score moved away from its seed.
        function answeredIds() {
            var out = Object.keys(answered);
            for (var oid in itemScores) {
                if (itemScores.hasOwnProperty(oid) && !answered[oid]
                        && itemScores[oid].scorepct !== seeds[oid]) {
                    out.push(oid);
                }
            }
            return out;
        }

        // Listen for the learner's own input on a package page. The iframe loads a new
        // document per package page, so this runs whenever the SCO talks to the API.
        function watchDocument(doc) {
            // Keep watching after the attempt starts: later pages still need to know
            // which of their iDevices the learner answers.
            if (!awaitInteraction || !doc || typeof doc.addEventListener !== 'function'
                    || watchedDocs.has(doc)) {
                return;
            }
            watchedDocs.add(doc);
            var onInput = function (event) {
                // Only real input counts: scripts dispatching events (jQuery .trigger(),
                // el.click()) do not answer.
                if (event.isTrusted) { noteInteraction(event.target); }
            };
            // Assistive technology activates controls with a bare click (screen reader
            // browse mode, voice and switch control) and dictation fills fields with
            // input/change, none of them preceded by a pointer or key event.
            ['pointerdown', 'touchstart', 'keydown', 'click', 'input', 'change'].forEach(function (type) {
                doc.addEventListener(type, onInput, true);
            });
            // A click inside an iframe nested in an iDevice (an applet, a video) never
            // reaches this document; the page's window loses focus to it instead. Any
            // other loss of focus (switching tabs, clicking the Moodle page) is not an
            // answer, even with a field inside an iDevice still focused.
            var win = doc.defaultView;
            if (win && typeof win.addEventListener === 'function' && setTimeoutFn) {
                win.addEventListener('blur', function () {
                    // The active element settles on the nested frame after the blur.
                    setTimeoutFn(function () {
                        var el = doc.activeElement;
                        if (el && EMBED_TAGS.indexOf(el.tagName) !== -1) { noteInteraction(el); }
                    }, 0);
                });
            }
        }

        // Whether the server recorded a commit. A 2xx status alone does not say so:
        // track.php is a Moodle AJAX script, and Moodle answers a failed one (expired
        // session, rejected key, database error) with HTTP 200 and the error in the
        // body, as it would a login page. The endpoint's own answer always has "ok",
        // also when it is false (the attempt is recorded, the gradebook refused the
        // grade), so that is what tells them apart. An answer that names an error (the
        // cap on attempts) recorded nothing, whatever its status.
        function recorded(xhr) {
            if (xhr.status < 200 || xhr.status >= 300) { return false; }
            try {
                var answer = JSON.parse(xhr.responseText);
                return !!answer && typeof answer.ok === 'boolean' && !answer.error;
            } catch (e) { return false; }
        }

        // Without interaction gating there is no attribution to report: omitting
        // answered keeps the server recording every scored iDevice.
        function payload() {
            var ids = awaitInteraction ? answeredIds() : undefined;
            var times = ids && {};
            (ids || []).forEach(function (oid) {
                if (answeredAt[oid]) { times[oid] = answeredAt[oid]; }
            });
            return buildPayload(cmid, session, cmi, itemScores, sesskey, ids,
                { answeredat: times, package: config.package });
        }

        // Every commit carries everything buffered, so the one still travelling is
        // dropped when another leaves: arriving last, it would put its older scores back.
        function supersede() {
            if (inflight) { inflight.abort(); inflight = null; }
        }

        // What a commit came to. LMSGetLastError answers it, and what is buffered is
        // taken as saved only if nothing was written since the commit left (sent is the
        // number of writes it carried): two answers can leave the values the same and
        // still differ in what was answered.
        function settle(ok, sent) {
            errCode = ok ? '0' : '101';
            if (ok) {
                retries = RETRIES;
                if (writes === sent) { dirty = false; }
            }
            return ok;
        }

        function send(sync) {
            if (destroyed) { return false; }
            // Before the attempt starts there is nothing to persist: report success and
            // keep the values buffered for the first real commit.
            if (!dirty || !started) { return true; }
            var sent = writes;
            var body = payload();
            supersede();
            try {
                var xhr = xhrFactory();
                // Synchronous when the package asks for a commit; async otherwise.
                xhr.open('POST', trackurl, sync !== true);
                xhr.setRequestHeader('Content-Type', 'application/json');
                if (sync === true) {
                    xhr.send(body);
                    // Synchronous: the status is known now. Keep dirty on failure so
                    // the buffered score is retried instead of being silently lost.
                    var ok = settle(recorded(xhr), sent);
                    if (!ok) { retry(); }
                    return ok;
                }
                // Async: clear dirty ONLY after the server confirms it recorded the commit,
                // and only if nothing was written meanwhile. On failure dirty stays set
                // and the commit is sent again (a failed autocommit must never silently
                // drop a grade write to the gradebook).
                xhr.onload = function () {
                    inflight = null;
                    if (destroyed) { return; }
                    if (!settle(recorded(xhr), sent)) { retry(); }
                };
                // A request given up on fires timeout, not error.
                xhr.onerror = xhr.ontimeout = function () {
                    inflight = null;
                    if (destroyed) { return; }
                    settle(false, sent);
                    retry();
                };
                // Only here: a synchronous request in a page throws if given a limit.
                xhr.timeout = REQUEST_TIMEOUT;
                inflight = xhr;
                xhr.send(body);
                return true;
            } catch (e) { inflight = null; settle(false, sent); retry(); return false; }
        }

        // Autocommit: after 500 ms with no new SetValue, persist.
        function schedule(delay) {
            if (autoTimer && clearTimeoutFn) { clearTimeoutFn(autoTimer); }
            if (setTimeoutFn && !destroyed) {
                autoTimer = setTimeoutFn(function () { autoTimer = null; send(false); }, delay || 500);
            }
        }

        // A commit the server did not record is sent again by itself a few times, unless
        // a newer one is already due: after the last answer on a page nothing else
        // writes, so nothing else would send it.
        function retry() {
            if (retries > 0 && !autoTimer) {
                retries--;
                schedule(RETRY_DELAY);
            }
        }

        // The page is being left. A synchronous request is refused there (Chromium) and
        // an ordinary one dies with the page, so what is still buffered goes in a request
        // the browser finishes by itself. Nobody is left to read its answer: should the
        // page live on (it was only put aside), the next commit sends it all again.
        // A body the browser would refuse to keep alive goes synchronously instead, as
        // where keepalive is missing: Firefox and Safari still send it, Chromium cannot.
        function flush() {
            if (keepalive && dirty && started) {
                var body = payload();
                if (byteLength(body) <= KEEPALIVE_LIMIT) {
                    supersede();
                    if (keepalive(trackurl, body) !== false) { return; }
                }
            }
            if (autoTimer && clearTimeoutFn) { clearTimeoutFn(autoTimer); }
            autoTimer = null;
            send(true);
        }

        // On each suspend_data write, capture the just-scored iDevice by objectid while
        // the scoring page is still loaded in the iframe (DEC-5-01).
        function handleSuspend(value) {
            var doc = getScoringDocument();
            var newParsed = parseSuspend(value);
            var domMap = resolveObjectMap(doc);
            var result = captureItemScores(newParsed, prevSuspend, domMap);
            // Until the learner touches the page, the package only writes what it restores
            // on load. For a result the server holds that is not an answer: two viewers on
            // one attempt each leave their own payload behind, and neither payload knows
            // what the other viewer recorded (DEC-193-01). The held result stands.
            var restoring = awaitInteraction && !(interactedDoc && interactedDoc === doc);
            for (var oid in result.delta) {
                if (result.delta.hasOwnProperty(oid) && !(restoring && heldIds[oid])) {
                    if (!seeds.hasOwnProperty(oid)) { seeds[oid] = result.delta[oid].scorepct; }
                    itemScores[oid] = result.delta[oid];
                    answeredAt[oid] = now();
                }
            }
            prevSuspend = result.prev;
        }

        // The package page the learner is on, relative to the package root. The package
        // brings its own menu, so the only way to reopen the page the learner left is to
        // remember it here (DEC-193-01).
        var contentbase = config.contentbase;
        var lastLocation = config.location || 'index.html';
        // One position travels at a time, so an older one can never reach the server
        // after a newer one; the newest waiting goes once the one in flight is answered.
        // A position the server did not answer for is sent again, a few times, while the
        // learner stays on that page: closing the tab there would reopen the page before.
        var locationBusy = false, locationTries = 0, locationTimer = null;
        function postLocation() {
            if (destroyed || locationBusy) { return; }
            var path = lastLocation;
            locationBusy = true;
            var done = function (answered) {
                locationBusy = false;
                if (destroyed) { return; }
                if (path !== lastLocation) { postLocation(); return; }
                if (!answered && locationTries > 0 && setTimeoutFn) {
                    locationTries--;
                    locationTimer = setTimeoutFn(function () {
                        locationTimer = null;
                        if (path === lastLocation) { postLocation(); }
                    }, 5000);
                }
            };
            try {
                var xhr = xhrFactory();
                xhr.open('POST', trackurl, true);
                xhr.setRequestHeader('Content-Type', 'application/json');
                xhr.onload = function () { done(locationAnswered(xhr)); };
                xhr.onerror = function () { done(false); };
                xhr.send(JSON.stringify({ id: cmid, sesskey: sesskey, cmi: {}, location: path }));
            } catch (e) { done(false); }
        }
        // Whether the server answered for the position: it stored it, or no retry would
        // change its answer (not a page of the package, a preview). Anything else may go
        // through when sent again: track.php is a Moodle AJAX script, which reports a
        // failure (an expired session, a lock held too long) with HTTP 200 and the error
        // in the body.
        function locationAnswered(xhr) {
            if (xhr.status < 200 || xhr.status >= 300) { return false; }
            try {
                var answer = JSON.parse(xhr.responseText);
                return !!answer && ['stored', 'invalid', 'ignored'].indexOf(answer.location) !== -1;
            } catch (e) { return false; }
        }
        function reportLocation(href) {
            if (!contentbase || typeof href !== 'string' || href.indexOf(contentbase) !== 0) { return; }
            var path;
            try {
                path = decodeURIComponent(href.slice(contentbase.length).split(/[?#]/)[0]) || 'index.html';
            } catch (e) { return; }
            if (path === lastLocation) { return; }
            lastLocation = path;
            // The new page gets its own tries, and the old one's no longer matter.
            locationTries = 3;
            if (locationTimer && clearTimeoutFn) { clearTimeoutFn(locationTimer); }
            locationTimer = null;
            postLocation();
        }
        // load does not bubble, but a capturing listener on the document sees the iframe's:
        // the iframe is written to the page after this script runs.
        var onFrameLoad = null;
        if (contentbase && typeof document !== 'undefined' && document.addEventListener) {
            onFrameLoad = function (event) {
                var frame = event.target;
                if (!frame || frame.id !== 'exelearningobject') { return; }
                // A page on another origin cannot be read, and is not a package page.
                try { reportLocation(frame.contentWindow.location.href); } catch (e) { /* Not ours. */ }
            };
            document.addEventListener('load', onFrameLoad, true);
        }

        var api = {
            // Each page of the package starts here, and the wrapper gives up on a page
            // whose last error is not 0: the error of an earlier commit ends with it.
            LMSInitialize:   function () { errCode = '0'; watchDocument(getScoringDocument()); return 'true'; },
            LMSFinish:       function () { send(true); return 'true'; },
            LMSCommit:       function () { return send(true) ? 'true' : 'false'; },
            LMSGetValue:     function (k) { return cmi[k] || ''; },
            LMSSetValue:     function (k, v) {
                var doc = getScoringDocument();
                watchDocument(doc);
                // A new write is a new commit, with its own tries should it fail.
                cmi[k] = String(v); dirty = true; writes++; retries = RETRIES;
                if (interactedDoc && interactedDoc === doc && SCORE_KEYS.indexOf(k) !== -1) {
                    started = true;
                    // The write answers the iDevice the learner last interacted with,
                    // not every iDevice touched before it: clicking a question's text
                    // or opening a hint answers nothing.
                    if (lastIdevice) { answered[lastIdevice] = true; }
                }
                // Resolve per-iDevice scores to stable objectids while the scoring
                // page is still loaded in the iframe (DEC-5-01).
                if (k === 'cmi.suspend_data') {
                    handleSuspend(cmi[k]);
                    schedule();
                }
                // Autocommit on critical keys so the grade reaches the gradebook
                // even if eXeLearning does not call Commit explicitly.
                if (k !== 'cmi.suspend_data' && SCORE_KEYS.indexOf(k) !== -1) {
                    schedule();
                }
                return 'true';
            },
            LMSGetLastError: function () { return errCode; },
            LMSGetErrorString:  function () { return ''; },
            LMSGetDiagnostic:   function () { return ''; },
        };

        // A request still travelling is left to arrive: aborting it could lose what the
        // server was about to record. Only what this tracker would do next is stopped,
        // and answers still to come are ignored.
        function destroy() {
            destroyed = true;
            if (autoTimer && clearTimeoutFn) { clearTimeoutFn(autoTimer); }
            autoTimer = null;
            if (locationTimer && clearTimeoutFn) { clearTimeoutFn(locationTimer); }
            locationTimer = null;
            if (bindUnload && typeof window !== 'undefined' && window.removeEventListener) {
                window.removeEventListener('pagehide', flush);
            }
            if (onFrameLoad) { document.removeEventListener('load', onFrameLoad, true); }
        }

        // Persist when the page is left. pagehide, not beforeunload: it is the one every
        // browser fires, phones included.
        if (bindUnload && typeof window !== 'undefined' && window.addEventListener) {
            window.addEventListener('pagehide', flush);
        }

        return { api: api, destroy: destroy, noteInteraction: noteInteraction, reportLocation: reportLocation };
    }

    var exp = {
        parseSuspend: parseSuspend,
        resolveObjectMap: resolveObjectMap,
        captureItemScores: captureItemScores,
        buildPayload: buildPayload,
        createScormApi: createScormApi
    };
    // Test runner (Vitest/Node) consumes module.exports; the guard keeps a browser
    // <script> from throwing on the undefined `module`.
    if (typeof module !== 'undefined' && module.exports) { module.exports = exp; }
    // Browser bootstrap (view.php) consumes window.exeScormTracker.
    if (typeof window !== 'undefined') { window.exeScormTracker = exp; }
})();
