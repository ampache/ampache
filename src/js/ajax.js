
/* vim:set softtabstop=4 shiftwidth=4 expandtab:
*
* LICENSE: GNU Affero General Public License, version 3 (AGPL-3.0-or-later)
 * Copyright Ampache.org, 2001-2024
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 */

import { hoistMaterialSymbols } from "./symbols.js";

function hasScriptableUrlScheme(url) {
    var scheme = String(url).replace(/[\u0000-\u0020\u00a0\u1680\u2000-\u200d\u2028\u2029\u202f\u205f\u3000\ufeff]/g, "");

    return /^(?:javascript|data|vbscript):/i.test(scheme);
}

// Delegated click handler for Ajax buttons rendered by Ajax::button()
// with data-* attributes. This replaces the per-button inline <script>
// observers and replays exactly the same logic: update_action() first,
// then optional confirm(), then ajaxPost()/ajaxPut() with the element
// id as source. Delegating on document also covers buttons injected
// dynamically through AJAX content updates.
$(document).on("click", "a[data-ajax='1']", function (event) {
    event.preventDefault();

    var $link = $(this);
    var url = $link.attr("data-ajax-url");
    var post = $link.attr("data-ajax-post");
    var confirmText = $link.attr("data-ajax-confirm");
    var notice = $link.attr("data-ajax-notice");
    var source = this.id || "";

    // Keep the historical order: update_action() runs before confirm().
    // Use the window function so template overrides (html5 player) apply.
    window.update_action();

    function run() {
        // a long action renders nothing back, so without this the click looks like it did nothing
        if (notice) {
            displayNotification(notice, 5000);
        }
        if (post) {
            ajaxPost(url, post, source);
        } else {
            ajaxPut(url, source);
        }
    }

    // Non-blocking confirm so playback is not paused while the dialog is open.
    if (confirmText) {
        window.ampacheConfirm(confirmText).then(function (ok) {
            if (ok) {
                run();
            }
        });

        return;
    }

    run();
});

// Delegated confirm for plain links carrying data-confirm (replacing the old inline
// onclick="return confirm(...)"). We keep the link's original href untouched: on accept we replay
// a native click so whatever the href does (NavigateTo(...), a real navigation, ...) runs exactly
// as before, just without the blocking native confirm() that pauses the web player.
$(document).on("click", "a[data-confirm]", function (event) {
    var element = this;
    var $link = $(element);

    // Second pass: our own replayed click. Let it proceed to the browser default untouched.
    if ($link.data("ampConfirmed")) {
        $link.removeData("ampConfirmed");

        return;
    }

    event.preventDefault();
    window.ampacheConfirm($link.attr("data-confirm")).then(function (ok) {
        if (!ok) {
            return;
        }
        $link.data("ampConfirmed", true);
        element.click();
    });
});

// Dismiss a notification on click, which matters for a sticky one (timeout 0) left up until acknowledged
$(document).on("click", "#notification", function () {
    clearNotification();
});

// Some cutesy flashing thing while we run
$(document).ajaxSend(function () {
    $("#ajax-loading").show();
});
$(document).ajaxComplete(function () {
    $("#ajax-loading").hide();
});

// Lift the sprite the page arrived with out of #guts before anything can replace it, then do the same
// for every fragment that lands afterwards. ajaxComplete rather than ajaxSuccess so a handler that
// renders an error body is covered too; both fire after the success callback has put the markup in the
// DOM, and still inside the same task, so nothing is ever painted with a dangling <use>.
$(document).ready(function () {
    hoistMaterialSymbols();
});
$(document).ajaxComplete(function () {
    hoistMaterialSymbols();
});

// An expired session makes a dataType: "xml" call (ajaxPut/ajaxPost and friends) land on the login
// page instead, which fails XML parsing and fires here with no visible effect otherwise -- every
// quick-action button in the app would just silently stop responding. jQuery still fills in
// responseText on a parse failure, so check it for the login page's marker and reload the whole window.
var sessionExpiredRedirect = false;
$(document).ajaxError(function (event, jqXHR) {
    if (sessionExpiredRedirect) {
        return;
    }
    if (typeof jqXHR.responseText === "string" && jqXHR.responseText.indexOf("id=\"loginPage\"") !== -1) {
        sessionExpiredRedirect = true;
        window.location.reload();
    }
});

// going back over a #anchor must not re-fetch the page already rendered into #content
var loadedPage = window.location.pathname + window.location.search;

$(function() {

    $("body").delegate("a", "click", function() {
        // art opens full size over the page, not as a page of its own
        if (this.hasAttribute("data-lightbox")) {
            openLightbox(this.href, this.title);
            return false;
        }

        var link = $(this).attr("href");
        if (typeof link !== "undefined" && link !== "" && !hasScriptableUrlScheme(link) && link.charAt(0) !== "#" && typeof link !== "undefined" && typeof $(this).attr("onclick") === "undefined" && typeof $(this).attr("data-confirm") === "undefined" && !$(this).hasClass("nohtml") && $(this).attr("target") !== "_blank") {
            // Ajax load Ampache pages only
            if (ampacheUrl(link)) {
                navigateToUrl(appendDeleteBurl(link));
                return false;
            }
        }
    });

    $("body").delegate("form", "submit", function(e) {
        // The login and export forms, and anything aimed at its own target, must navigate normally
        var formName = $(this).attr("name");
        var target   = $(this).attr("target");
        if (formName === "login" || formName === "export" || (typeof target !== "undefined" && target !== "")) {
            return;
        }

        var formURL = $(this).attr("action");
        if (typeof formURL !== "string" || formURL === "" || hasScriptableUrlScheme(formURL)) {
            return;
        }

        // A chosen file can't travel through serializeArray(), so post the whole form as multipart
        // FormData instead. Letting it fall through to a native submit would reload the document,
        // which destroys the web player (it is an ajax-filled div with no state anywhere else).
        // Checked per input via .files so a file in any position counts, not just the first one.
        var hasFile = $(this).find("input[type=file]").filter(function () {
            return this.files && this.files.length > 0;
        }).length > 0;

        var options = {
            url: formURL,
            type: "POST",
            success: function (data, status, jqXHR) {
                loadContentData(data, status, jqXHR);
                // point the address bar at the page the post just rendered
                var posted = ampacheUrl(formURL);
                if (posted) {
                    history.replaceState(null, "", posted.href);
                }
            },
            error: function (jqXHR, status, errorThrown) {
                alert(errorThrown);
            }
        };

        if (hasFile) {
            // sending a file body on a synchronous XHR is deprecated and browsers refuse it for larger payloads
            options.data        = new FormData(this);
            options.processData = false;
            options.contentType = false;
        } else {
            // async, so a slow request (e.g. deleting an album's files) doesn't freeze the tab and interrupt playback while it's in flight
            options.data = $(this).serializeArray();
        }

        $.ajax(options);

        e.preventDefault();
    });

    // Back/forward. history.pushState doesn't fire this, so it only runs for real history moves.
    $(window).on("popstate", function () {
        if (window.location.pathname + window.location.search === loadedPage) {
            return; // fragment-only move, the rendered page is already the right one
        }
        loadContentPage(window.location.href);
    });

    // Legacy hash bookmarks (/index.php#browse.php?action=album) still resolve, and upgrade
    // themselves to the real url. Same single extra fetch these bookmarks have always cost.
    var legacy = window.location.hash.substring(1);
    // only a ui page is upgraded: the fragment is anyone's to write, and api or media urls must not be loaded into the document
    if (legacy && /^(admin\/)?[a-z_]+\.php(\?|$)/i.test(legacy)) {
        var legacyTarget = ampacheUrl(jsWebPath + "/" + legacy);
        if (legacyTarget) {
            history.replaceState(null, "", legacyTarget.href);
            loadContentPage(legacyTarget.href);
        }
    }

});

$(document).ajaxSuccess(function() {
    // the page path relative to the web root ("browse.php?action=album"), which is what the hash
    // used to hold, so the regex chain and the 'admin/catalog' style comparisons below still match
    var title = ampachePagePath().replace(/[#$&=_]/g, '');
    title = title.replace(/\?.*/gi, '');
    title = title.replace(/\b(?:action|type|tab|.php|\[\]|[a-z]* id|[0-9]*)\b/gi, '');
    title = title.trim();
    if (jsAmpConfigSongPageTitle) {
        // don't do anything
    } else if (title === 'index') {
        document.title = jsSiteTitle + ' | ' + jsHomeTitle;
    } else if (title === 'browse') {
        document.title = jsSiteTitle + ' | ' + jsBrowseMusicTitle;
    } else if (title === 'albums') {
        document.title = jsSiteTitle + ' | ' + jsAlbumTitle;
    } else if (title === 'artists') {
        document.title = jsSiteTitle + ' | ' + jsArtistTitle;
    } else if (title === 'song') {
        document.title = jsSiteTitle + ' | ' + jsSongTitle;
    } else if (title === 'democratic') {
        document.title = jsSiteTitle + ' | ' + jsDemocraticTitle;
    } else if (title === 'labels') {
        document.title = jsSiteTitle + ' | ' + jsLabelsTitle;
    } else if (title === 'mashup') {
        document.title = jsSiteTitle + ' | ' + jsDashboardTitle;
    } else if (title === 'podcast') {
        document.title = jsSiteTitle + ' | ' + jsPodcastTitle;
    } else if (title === 'podcast_episode') {
        document.title = jsSiteTitle + ' | ' + jsPodcastEpisodeTitle;
    } else if (title === 'radio') {
        document.title = jsSiteTitle + ' | ' + jsRadioTitle;
    } else if (title === 'video') {
        document.title = jsSiteTitle + ' | ' + jsVideoTitle;
    } else if (title === 'localplay') {
        document.title = jsSiteTitle + ' | ' + jsLocalplayTitle;
    } else if (title === 'random') {
        document.title = jsSiteTitle + ' | ' + jsRandomTitle;
    } else if (title === 'playlist') {
        document.title = jsSiteTitle + ' | ' + jsPlaylistTitle;
    } else if (title === 'smartplaylist') {
        document.title = jsSiteTitle + ' | ' + jsSmartPlaylistTitle;
    } else if (title === 'search') {
        document.title = jsSiteTitle + ' | ' + jsSearchTitle;
    } else if (title === 'preferences') {
        document.title = jsSiteTitle + ' | ' + jsPreferencesTitle;
    } else if (title === 'stats') {
        document.title = jsSiteTitle + ' | ' + jsStatisticsTitle;
    } else if (title === 'upload') {
        document.title = jsSiteTitle + ' | ' + jsUploadTitle;
    } else if (title === 'admin/catalog' || title === 'admin/index') {
        document.title = jsSiteTitle + ' | ' + jsAdminCatalogTitle;
    } else if (title === 'admin/users') {
        document.title = jsSiteTitle + ' | ' + jsAdminUserTitle;
    } else if (title === 'admin/mail') {
        document.title = jsSiteTitle + ' | ' + jsAdminMailTitle;
    } else if (title === 'admin/access') {
        document.title = jsSiteTitle + ' | ' + jsAdminManageAccessTitle;
    } else if (title === 'admin/preferences' || title === 'admin/system') {
        document.title = jsSiteTitle + ' | ' + jsAdminPreferencesTitle;
    } else if (title === 'admin/modules') {
        document.title = jsSiteTitle + ' | ' + jsAdminManageModulesTitle;
    } else if (title === 'admin/filter') {
        document.title = jsSiteTitle + ' | ' + jsAdminFilterTitle;
    } else if (title === 'admin/license') {
        document.title = jsSiteTitle + ' | ' + jsAdminLicenseTitle;
    } else {
        document.title = jsSiteTitle;
    }
});

// ajaxPost
// Post the contents of a form.
export function ajaxPost(url, input, source) {
    if ($(source)) {
        $(source).off("click");
    }
    $.ajax(url, { success: processContents, type: "post", data: $("#"+input).serialize() });
} // ajaxPost

// ajaxPut
// Get response from the specified URL.
export function ajaxPut(url, source) {
    if ($(source)) {
        $(source).off("click");
    }
    $.ajax(url, { success: processContents, type: "post", dataType: "xml" });
} // ajaxPut

// ajaxState
// Post the contents of a form without doing any observe() things.
export function ajaxState(url, input) {
    $.ajax({
        url     : url,
        type    : "POST",
        data    : $("#" + input).serialize(true),
        success : processContents
     });
} // ajaxState

// syncRowState
// A swapped fragment may carry data-row-enabled (0 or 1) and data-row-label, which the row around it follows.
function syncRowState() {
    var $row     = $(this).closest("tr");
    var disabled = $(this).attr("data-row-enabled") === "0";
    var label    = $(this).attr("data-row-label") || "";

    $row.toggleClass("withdrawn", disabled);
    if (disabled) {
        $row.attr({ "title": label, "data-withdrawn": label });
    } else {
        $row.removeAttr("title").removeAttr("data-withdrawn");
    }
} // syncRowState

// markNowPlaying
// Highlights the rows of the song the web player is on, in song lists as well as playlists and collections.
export function markNowPlaying() {
    $("tr.now-playing").removeClass("now-playing");
    if (window.AmpacheNowPlayingSong) {
        var songId = window.AmpacheNowPlayingSong;
        $("tr#song_" + songId + ", tr[data-object-type='song'][data-object-id='" + songId + "']").addClass("now-playing");
    }
} // markNowPlaying

// processContents
// Iterate over a response and do any updates we received.
export function processContents(data) {
    $(data).find("content").each(function () {
        // use id attribute selector as workaround for multiple identical IDs (e.g. rating)
        $("[id=" + $(this).attr("div")).html($(this).text());
        $("[id=" + $(this).attr("div")).find("[data-row-enabled]").each(syncRowState);
    });
    // One response, several target elements, but only the first fragment to use an icon carries its
    // definition -- park them all somewhere no later update can delete.
    hoistMaterialSymbols();
    markNowPlaying();
} // processContents

/* global jsWebPath */

export function loadContentData(data, status, jqXHR)
{
    var $response = $(data);
    var incoming  = new DOMParser().parseFromString(data, "text/html");

    // the swapped page carries its own tab title, and pushState navigation never applies it.
    // The web player wins while it is playing, so we only remember the page title in that case.
    if (incoming.title) {
        window.AmpachePageTitle = incoming.title;
        if (!window.AmpacheNowPlayingTitle) {
            document.title = incoming.title;
        }
    }

    // data needs a full document here (e.g. the login page after a session expired mid-navigation).
    if ($response.find("#guts").length === 0) {
        var incomingBody = incoming.body;

        $("body").undelegate("a");
        $("body").undelegate("form");
        document.body.id        = incomingBody.id;
        document.body.className = incomingBody.className;
        $("body").empty().append($(incomingBody.childNodes));
        // body was emptied, so the store went with it -- rebuild it from what just arrived
        hoistMaterialSymbols();

        return;
    }

    var $mainContent = $("#content");
    var $pageWrap    = $("#guts");
    $mainContent.empty().append($response.find("#guts"));
    // before the fade, so the incoming icons are defined by the time any of this is painted
    hoistMaterialSymbols($mainContent[0]);

    $mainContent.fadeIn(200, function() {
        $pageWrap.animate({
            height: $mainContent.height() + "px"
        });
    });
    initTabs();
    scrollToHash();
    markNowPlaying();
}

// The browser scrolls to a fragment on a real navigation, but an ajax swap replaces the content after
// it would have happened.
function scrollToHash()
{
    if (window.location.hash.length < 2) {
        return;
    }
    var target = document.getElementById(window.location.hash.slice(1));
    if (target) {
        target.scrollIntoView();
    }
}

export function loadContentPage(url)
{
    clearInterval(window.reloaditv);
    var loading = ampacheUrl(url);
    if (loading) {
        loadedPage = loading.pathname + loading.search;
    }
    var $mainContent = $("#content");

    $mainContent
        .find("#guts")
        .fadeOut(200, function() {
            $.get(url, function (data, status, jqXHR) {
                // a response that is not a page is never parsed as one
                if ((jqXHR.getResponseHeader("Content-Type") || "").indexOf("text/html") !== 0) {
                    window.location.href = url;
                    return;
                }
                loadContentData(data, status, jqXHR);
            }, "html");
        });
}

var sseSource = null;

// Whitelist of functions the SSE stream may invoke; messages are JSON {"fn": "...", "args": [...]}
// (emitted by SseApiApplication, Ui::update_text and AmpError::add). Lookups are deferred to call time
var sseHandlers = {
    "toggleVisible": function (element) { toggleVisible(element); },
    "displayNotification": function (message, timeout) { displayNotification(message, timeout); },
    "display_sse_error": function (error) { display_sse_error(error); },
    "stop_sse_worker": function () { stop_sse_worker(); }
};

export function sse_worker(url) {
    if(typeof(EventSource) !== "undefined") {
        sseSource = new EventSource(url);
        sseSource.onmessage = function(event) {
            var message;
            try {
                message = JSON.parse(event.data);
            } catch (e) {
                return;
            }
            if (message && Object.prototype.hasOwnProperty.call(sseHandlers, message.fn)) {
                sseHandlers[message.fn].apply(null, message.args || []);
            }
        };
        sseSource.onopen = function() {
            displayNotification(jsSseConnected, 5000);
        };
        sseSource.onerror = function() {
            displayNotification(jsSseError, 5000);
        };
    } else {
        // Server-Sent Events not supported, call the update in ajax and the output result
        $.get(url + "&html=1", function (data) {
            $("#guts").append(data);
        }, "html");
    }
}

export function stop_sse_worker() {
    if (sseSource !== null) {
        sseSource.close();
        sseSource = null;
    }
}

export function display_sse_error(error) {
    displayNotification(jsErrorTitle + ": " + error, 10000);
}