#<-----
AzuraCast Common Runtime
----->#

# Default Settings for AzuraCast Instances
init.daemon := false

log.stdout := true
log.file := false

settings.harbor.bind_addrs := ["0.0.0.0"]
settings.encoder.metadata.export := ["artist","title","album","song"]

settings.autocue.amplify_behavior := "keep"

#<-----
Settings
----->#

let settings.azuracast = ()

let settings.azuracast.liquidsoap_api_port = settings.make(
    description="The port number used by Liquidsoap for its HTTP API.",
    8004
)

let settings.azuracast.api_url = settings.make(
    description="The API URL used by AzuraCast API calls.",
    ""
)

let settings.azuracast.api_key = settings.make(
    description="An API key authorized to make internal API calls.",
    ""
)

let settings.azuracast.media_path = settings.make(
    description="The base path for local media, or 'api' to make API calls to retrieve media.'",
    "api"
)

let settings.azuracast.fallback_path = settings.make(
    description="The path for the fallback error message played when no audio is available.",
    "/usr/local/share/icecast/web/error.mp3"
)

let settings.azuracast.temp_path = settings.make(
    description="The path to write temporary files.",
    "/tmp"
)

let settings.azuracast.compute_autocue = settings.make(
    description="Whether to compute autocue metadata on-the-fly if AzuraCast does not have values specified.",
    false
)

let settings.azuracast.default_fade = settings.make(
    description="The default fade-in/fade-out value (in seconds).",
    0.0
)

let settings.azuracast.default_cross = settings.make(
    description="The default cross duration (in seconds).",
    0.0
)

let settings.azuracast.enable_crossfade = settings.make(
    description="Whether to enable crossfading by default.",
    false
)

let settings.azuracast.crossfade_type = settings.make(
    description="The type of crossfade (if enabled), between 'normal' and 'smart'.",
    "normal"
)

let settings.azuracast.crossfade_smart_high = settings.make(
    description="Smart crossfade: the dB level above which a track is considered 'loud'.",
    -15.0
)

let settings.azuracast.crossfade_smart_medium = settings.make(
    description="Smart crossfade: the dB level below which a track is considered quiet ('medium').",
    -32.0
)

let settings.azuracast.crossfade_smart_margin = settings.make(
    description="The dB difference above which two tracks are considered too different to overlap.",
    8.0
)

let settings.azuracast.request_timeout = settings.make(
    description="The timeout for requests (i.e. song requests and 'Next Song' resolution), in seconds.",
    20.0
)

let settings.azuracast.http_timeout = settings.make(
    description="The timeout for HTTP API requests, in seconds.",
    10.0
)

let settings.azuracast.live_broadcast_text = settings.make(
    description="The placeholder metadata when live DJs connect with no initial metadata.",
    "Live Broadcast"
)

let settings.azuracast.apply_amplify = settings.make(
    description="Apply amplification metadata to the stream signal.",
    true
)

let settings.azuracast.smart_duck_enabled = settings.make(
    description="When true, interrupting voiceover content smoothly ducks the underlying music bed.",
    false
)

let settings.azuracast.smart_duck_attenuation = settings.make(
    description="How much to lower the music bed while ducking (fraction of full volume, e.g. 0.2 = -14dB-ish).",
    0.2
)

let settings.azuracast.smart_duck_delay = settings.make(
    description="Reserved fade timing for smart ducking when supported by the active Liquidsoap smooth_add implementation.",
    3.0
)

let settings.azuracast.dry_air_grace = settings.make(
    description="Seconds the air may stay dry (no music, no voiceover) under smart ducking before the station fallback file takes over.",
    30.0
)

#<-----
Variables
----->#

let azuracast = ()

# True if the first "next song" hasn't been received yet, false if it has.
let azuracast.autodj_is_loading = ref(true)

# Number of attempts that have been made to ping the AutoDJ for the next song.
let azuracast.autodj_ping_attempts = ref(0)

# Whether the AzuraCast AutoDJ queue currently contains at least one unplayed item.
let azuracast.autodj_queue_ready = ref(false)

# Direct handle to the request.dynamic source that owns ordinary AutoDJ music.
# TOH/rigid clock events use this instead of trying to discover the source
# through temporary switch/crossfade wrappers. The placeholder is never aired.
let azuracast.autodj_transport = ref(blank(id="autodj_transport_placeholder", duration=0.))
let azuracast.autodj_transport_ready = ref(false)
# Seconds request.dynamic waits after a refused/empty nextsong before asking
# again. The Top-of-Hour lane shortens it while it holds the air so music
# resumes within ~1s of the ID/news releasing instead of up to 10s later.
let azuracast.autodj_retry_delay = ref(10.)
# While true, AutoDJ items are not pulled at all: a held item waits, unplayed,
# instead of running silently under a broadcast-clock lane (e.g. the TOH ID).
let azuracast.autodj_hold = ref(false)

# One-shot marker consumed by the cross operator after a broadcast-clock cut.
# Normal track transitions never set this flag and keep their configured fade.
let azuracast.autodj_clean_cut_pending = ref(false)

# Set by the Top-of-Hour runtime. True while the station ID is due within the
# outgoing item's crossfade window: the next item then waits for that item's last
# sample instead of starting under its fade-out. The crossfade started the next
# hour's held opener 3.9s before the 6:59:59 ID ("This Is Living", Wed
# 2026-12-30 06:59:55) and the ID cut it. Default: never.
let azuracast.crossfade_hold_next = ref(fun () -> false)

# request.dynamic exposes fetch(), but the generic source reference above does
# not retain that specialized method in its type. Publish a tiny callback so a
# broadcast-clock owner can prepare the fresh request while its audio gate stays
# closed. The default no-op is replaced when AutoDJ is initialized.
let azuracast.autodj_fetch_next = ref(fun () -> ())

# The request id of the transport's current request ("" when there is none).
# Published the same way as fetch() above: the generic source reference does
# not keep request.dynamic's current() method.
let azuracast.autodj_current_rid = ref(fun () -> "")

# The username/display name of the last authenticated DJ.
let azuracast.last_authenticated_dj = ref("")
let azuracast.last_authenticated_dj_name = ref("")

# The username/display name of the current live DJ.
let azuracast.live_dj = ref("")
let azuracast.live_dj_name = ref("")

# Whether Liquidsoap is currently transitioning to a live stream.
let azuracast.to_live = ref(false)

# Whether a DJ is successfully authenticated (and thus live broadcasting is enabled).
let azuracast.live_enabled = ref(false)

# The last non-jingle artist and title metadata.
let azuracast.last_title = ref("")
let azuracast.last_artist = ref("")

#<-----
Utility Functions
----->#

%include "./crossfade.liq"
%include "./utilities.liq"

# Transport for HTTPS outputs.
https_transport = http.transport.ssl()
ignore(https_transport)

#<-----
Liquidsoap HTTP API
----->#

def azuracast.http_api_log_requests(req, res, next)
    started_at = time()
    next(req, res)
    req_duration = time() - started_at

    log(label="http", "#{req.method} #{req.path} #{res.status_code.current()} #{req_duration}")
end

harbor.http.middleware.register(azuracast.http_api_log_requests)
  
def azuracast.http_api_check_token(req, res, next)
    if req.headers["x-liquidsoap-api-key"] != settings.azuracast.api_key() then
        res.status_code(401)
    else
        next(req, res)
    end
end

harbor.http.middleware.register(azuracast.http_api_check_token)

def azuracast.start_http_api(~port=null) = 
    port = port ?? settings.azuracast.liquidsoap_api_port()
    server.harbor(port=port)
end

#<-----
API Utilities
----->#

def azuracast.api_call(~timeout=null, ~log_response=true, endpoint_url, payload) =
    timeout = timeout ?? settings.azuracast.http_timeout()
    full_url = "#{settings.azuracast.api_url()}/#{endpoint_url}"

    if log_response then
        log(
            level=3,
            label="azuracast.api",
            "API #{endpoint_url} - Sending POST request to '#{full_url}' with body: #{payload}"
        )
    end

    try
        response = http.post(full_url,
            headers=[
                ("Content-Type", "application/json"),
                ("User-Agent", "Liquidsoap AzuraCast"),
                ("X-Liquidsoap-Api-Key", "#{settings.azuracast.api_key()}")
            ],
            timeout=timeout,
            data=payload
        )

        if log_response then
            log(
                level=3,
                label="azuracast.api",
                "API #{endpoint_url} - Response (#{response.status_code}): #{response}"
            )
        end

        if response.status_code != 200 then
            null
        else
            "#{response}"
        end
    catch err do
        log(
            level=2,
            label="azuracast.api",
            "API #{endpoint_url} - Error: #{error.kind(err)} - #{error.message(err)}"
        )
        
        null
    end
end

# AzuraCast protocol implementation.
def azuracast.media_protocol(~rlog:_,~maxtime,arg) =
    station_media_dir = settings.azuracast.media_path()
    if station_media_dir == "api" then
        timeout = 1000.0 * (maxtime - time())

        j = json()
        j.add("uri", arg)

        try
            api_response = azuracast.api_call(timeout=timeout, "cp", json.stringify(j))

            if null.defined(api_response) then
                let json.parse (
                    {
                        uri,
                        isTemp
                    } : {
                        uri: string,
                        isTemp: bool
                    }
                ) = null.get(api_response)

                if isTemp then
                    "tmp:#{uri}"
                else
                    "#{uri}"
                end
            else 
                null
            end
        catch err do
            log(
                level=1,
                label="azuracast.media_protocol",
                "ERROR parsing JSON: #{err}"
            )

            null
        end
    else
        "#{station_media_dir}/#{arg}"
    end
end

protocol.add(
    "media",
    azuracast.media_protocol,
    doc="Pull files from AzuraCast media directory.",
    syntax="media:uri"
)

#<-----
AutoCue
----->#

def azuracast.autocue(
    ~request_metadata,
    ~file_metadata,
    filename
) =
    label="azuracast.autocue"

    # Check if `"azuracast_autocue"` is present and set to `"true"`. If so, use azuracast autocue implementation:
    if list.assoc(default="false", "azuracast_autocue", request_metadata) == "true" then
        def azuracast_optional_start_next = 
            if list.assoc.mem("autocue_start_next", request_metadata) then
                { start_next = float_of_string(list.assoc("autocue_start_next", request_metadata)) }
            else
                { }
            end
        end

        def azuracast_optional_amplify =
            if list.assoc.mem("liq_amplify", request_metadata) then
                { amplify = list.assoc("liq_amplify", request_metadata) }
            else
                { }
            end
        end

        autocue_result = {
            cue_in = float_of_string(list.assoc("autocue_cue_in", request_metadata)),
            cue_out = float_of_string(list.assoc("autocue_cue_out", request_metadata)),
            fade_in = float_of_string(list.assoc("autocue_fade_in", request_metadata)),
            fade_out = float_of_string(list.assoc("autocue_fade_out", request_metadata)),
            ...azuracast_optional_start_next,
            ...azuracast_optional_amplify
        }

        log(
            level=3,
            label=label,
            "AzuraCast AutoCue data: #{autocue_result}."
        )

        autocue_result
    elsif settings.azuracast.compute_autocue() then
        log(
            level=2,
            label=label,
            "Cache missed; computing AutoCue values."
        )

        let autocue_result = autocue.internal.implementation(
            request_metadata=request_metadata, 
            file_metadata=file_metadata,
            filename
        )

        # Save cache back to AzuraCast.
        if list.assoc(default="", "azuracast_cache_key", request_metadata) != "" then
            cache_key = list.assoc("azuracast_cache_key", request_metadata);
            log(
                level=2,
                label=label,
                "Saving cache to AzuraCast (key #{cache_key})"
            )
            
            def f() =
                _ = azuracast.api_call(
                    timeout=5.0,
                    "savecache",
                    json.stringify({
                        cache_key = cache_key,
                        data = autocue_result
                    })
                )
            end
        
            thread.run(fast=false, f)
        end

        # A computed AutoCue ignores AzuraCast's own cue-out, which carries the
        # Top-of-Hour / Clock Wheel play cap. Clamp to it (the cache above keeps
        # the natural values) so a capped song fades out before the ID instead
        # of running its natural length into the ID's cut.
        cap = float_of_string(default=0.0, list.assoc(default="", "autocue_cue_out", request_metadata))
        if cap > 0.0 and null.defined(autocue_result) then
            r = null.get(autocue_result)
            if cap < r.cue_out then
                cue_out = max(r.cue_in + 1.0, cap)
                fade_out = min(r.fade_out, cue_out - r.cue_in)
                start_next = min(r?.start_next ?? (cue_out - fade_out), cue_out - fade_out)
                log(
                    level=3,
                    label=label,
                    "Applied AzuraCast cue-out cap: #{r.cue_out}s -> #{cue_out}s."
                )
                null({...r, cue_out = cue_out, fade_out = fade_out, start_next = start_next})
            else
                autocue_result
            end
        else
            autocue_result
        end
    else
        null
    end
end

enable_autocue_metadata()
autocue.register(name="azuracast", azuracast.autocue)
settings.autocue.preferred := "azuracast"

#<-----
AutoDJ
----->#

# AutoDJ Next Song Script
def azuracast.autodj_next_song() =
    try
        api_response = azuracast.api_call(
            "nextsong",
            ""
        )

        if null.defined(api_response) then
            let json.parse (
                {
                    uri,
                } : {
                    uri: string,
                }
            ) = null.get(api_response)

            request.create(uri)
        else 
            null
        end
    catch err do
        log(
            level=1,
            label="azuracast.autodj",
            "ERROR parsing JSON: #{err}"
        )

        null
    end
end

# Cache AutoDJ queue readiness for source-selection predicates.
# On API or JSON errors, retain the last known state to avoid source flapping.
def azuracast.update_autodj_queue_status() =
    try
        api_response = azuracast.api_call(
            timeout=2.0,
            log_response=false,
            "queuestatus",
            ""
        )

        if null.defined(api_response) then
            let json.parse (
                {
                    ready,
                } : {
                    ready: bool,
                }
            ) = null.get(api_response)

            azuracast.autodj_queue_ready := ready
        end
    catch err do
        log(
            level=2,
            label="azuracast.autodj",
            "ERROR updating AutoDJ queue status: #{error.kind(err)} - #{error.message(err)}"
        )
    end

    1.0
end

# Delayed ping for AutoDJ Next Song
def azuracast.wait_for_next_song(autodj) = 
    azuracast.autodj_ping_attempts := azuracast.autodj_ping_attempts() + 1

    if source.is_ready(autodj) then
        log(
            level=2,
            label="azuracast.autodj",
            "AutoDJ is ready!"
        )

        azuracast.autodj_is_loading := false
        -1.0
    elsif azuracast.autodj_ping_attempts() > 200 then
        log(
            level=1,
            label="azuracast.autodj",
            "ERROR: AutoDJ could not be initialized within the specified timeout."
        )

        azuracast.autodj_is_loading := false
        -1.0
    else
        0.5
    end
end

# Permanently discard the ordinary AutoDJ request that is currently playing.
# This direct handle is deliberately below fallbacks, switches and crossfades,
# so a broadcast-clock interruption cannot accidentally skip only a wrapper and
# leave the same request parked to resume later.
def azuracast.discard_autodj_current() =
    if azuracast.autodj_transport_ready() then
        source.skip(azuracast.autodj_transport())
        log(level=2, label="azuracast.autodj", "Discarded current AutoDJ transport request.")
    end
end

# Broadcast-clock discard. Arm the cross operator before skipping the real
# request.dynamic leaf. The next cross boundary must omit old.source entirely;
# otherwise Liquidsoap deliberately overlaps the buffered old tail with the new
# request and the interrupted song becomes audible again after the clock item.
# The pending guard also prevents TOH->rigid handoff from skipping two songs.
def azuracast.discard_autodj_current_cleanly() =
    if azuracast.autodj_transport_ready() and not azuracast.autodj_clean_cut_pending() then
        azuracast.autodj_clean_cut_pending := true
        source.skip(azuracast.autodj_transport())
        log(level=2, label="azuracast.autodj", "Armed clean cross boundary and discarded current AutoDJ transport request.")
    end
end

# Prepare a fresh AutoDJ request without opening the broadcast-clock audio gate.
# This is intentionally explicit rather than globally enabling request.dynamic
# prefetch, which could pull a song across unrelated programme boundaries.
def azuracast.prefetch_autodj_next() =
    if azuracast.autodj_transport_ready() then
        fetch_next = azuracast.autodj_fetch_next()
        fetch_next()
        log(level=2, label="azuracast.autodj", "Prefetch requested for fresh AutoDJ transport request.")
    end
end

# True only when the direct AutoDJ transport has a request ready to produce.
def azuracast.autodj_fresh_ready() =
    azuracast.autodj_transport_ready() and source.is_ready(azuracast.autodj_transport())
end

# True only when the transport's current request has itself produced audio.
# request.dynamic makes the next request "current" the moment the old one is
# skipped, or when its readiness is checked, before it plays one frame, while
# elapsed() and last_metadata() still describe the request that aired last.
# So elapsed() alone cannot tell "mid-song" from "loaded, never aired": the
# 8:59:59 ID read the 6:59:59-cut song's 189s and cut the 9:00 opener that had
# been loaded under the Morning Show and never aired (Thu 2026-12-31, Tue
# 2026-12-29). The request id in last_metadata() names the request that aired.
def azuracast.autodj_current_aired() =
    current_rid_of = azuracast.autodj_current_rid()
    current_rid = current_rid_of()
    aired_rid = list.assoc(default="", "rid", azuracast.autodj_transport().last_metadata() ?? [])
    azuracast.autodj_transport_ready() and current_rid != "" and current_rid == aired_rid
end

def azuracast.enable_autodj(s) =
    dynamic = request.dynamic(
        id="next_song", 
        timeout=settings.azuracast.request_timeout(), 
        retry_delay={azuracast.autodj_retry_delay()}, 
        azuracast.autodj_next_song
    )

    # Publish the real request.dynamic transport for broadcast-clock controls.
    # Anything faded/cut by TOH or a rigid programme can now be destroyed at
    # the source instead of relying on source.effective() through wrappers.
    azuracast.autodj_transport := dynamic
    azuracast.autodj_transport_ready := true
    azuracast.autodj_fetch_next := fun () -> dynamic.fetch()
    azuracast.autodj_current_rid := fun () -> begin
        r = dynamic.current()
        if null.defined(r) then string(request.id(null.get(r))) else "" end
    end

    # replay_metadata = false: returning from the hold (or startup) blank to the
    # transport, the fallback re-sent the transport's last title -- the song the
    # Top-of-Hour ID had just discarded -- in the same instant as the held item's
    # own start. The server logged the discarded song and the real item got no
    # feedback (9:00:39 Wed 2026-12-30). Each new request sends its own metadata.
    dynamic_startup = fallback(
        id = "dynamic_startup",
        track_sensitive = false,
        replay_metadata = false,
        [
            source.available(dynamic, {not azuracast.autodj_hold()}),
            source.available(
                blank(id = "autodj_hold_blank"),
                {azuracast.autodj_hold()}
            ),
            source.available(
                blank(id = "autodj_startup_blank", duration = 120.),
                predicate.activates({azuracast.autodj_is_loading()})
            )
        ]
    )
    
    s = fallback(id="autodj_fallback", track_sensitive = true, [dynamic_startup, s])

    ref_dynamic = ref(dynamic);
    thread.run.recurrent(delay=0.25, { azuracast.wait_for_next_song(ref_dynamic()) })

    s
end

#<-----
Live Streamers/DJs
----->#

# DJ Authentication
def azuracast.dj_auth(auth_info) =
    try
        api_response = azuracast.api_call(
            timeout=5.0,
            "auth",
            json.stringify(auth_info)
        )

        if null.defined(api_response) then
            let json.parse (
                {
                    allow,
                    username,
                    display_name,
                } : {
                    allow: bool,
                    username: string?,
                    display_name: string?,
                }
            ) = null.get(api_response)

            if allow then
                azuracast.last_authenticated_dj := null.get(default='', username)
                azuracast.last_authenticated_dj_name := null.get(
                    default=settings.azuracast.live_broadcast_text(),
                    display_name
                )

                true
            else
                false
            end
        else 
            false
        end
    catch err do
        log(
            level=1,
            label="azuracast.streamer",
            "ERROR parsing JSON: #{err}"
        )

        false
    end
end

def azuracast.live_connected(header) =
    dj = azuracast.last_authenticated_dj()
    dj_name = azuracast.last_authenticated_dj_name()

    log(
        level=2,
        label="azuracast.dj",
        "DJ Source connected! Last authenticated DJ: #{dj} (#{dj_name}) - #{header}"
    )

    azuracast.live_enabled := true
    azuracast.live_dj := dj
    azuracast.live_dj_name := dj_name

    def f() =
        _ = azuracast.api_call(
            timeout=5.0,
            "djon",
            json.stringify({
                user = azuracast.live_dj()
            })
        )
    end

    thread.run(fast=false, f)
end

def azuracast.live_disconnected() =
    azuracast.live_enabled := false

    def f() =
        _ = azuracast.api_call(
            timeout=5.0,
            "djoff",
            json.stringify({
                user = azuracast.live_dj()
            })
        )

        azuracast.live_dj := ""
        azuracast.live_dj_name := ""
    end

    thread.run(fast=false, f)
end

#<-----
Live-aware Crossfade
----->#

def azuracast.live_aware_crossfade_impl(old, new) =
    log.info(label="azuracast.crossfade", "Crossfading")
    list.iter(
        fun (m) -> log.info(label="azuracast.crossfade", "Old metadata: #{fst(m)} -> #{snd(m)}"),
        metadata.cover.remove(old.metadata)
    )
    list.iter(
        fun (m) -> log.info(label="azuracast.crossfade", "New metadata: #{fst(m)} -> #{snd(m)}"),
        metadata.cover.remove(new.metadata)
    )

    hold_next = azuracast.crossfade_hold_next()
    if azuracast.autodj_clean_cut_pending() then
        # A broadcast-clock owner already faded the old programme to zero and
        # directly skipped its request.dynamic request. `cross` normally retains
        # and overlaps the buffered old tail at this boundary, which is exactly
        # what makes a cut song briefly reappear after TOH. Consume the one-shot
        # marker and expose only the fresh source. No old frames are mixed.
        azuracast.autodj_clean_cut_pending := false
        log.info(label="azuracast.crossfade", "Broadcast-clock clean cut: discarded buffered old crossfade tail.")
        new.source
    elsif hold_next() then
        # The ID is due before this crossfade would end: no overlap. The
        # outgoing item plays to its last sample (the fit lands that on the ID
        # target); the next one only starts after it, under the ID, where the
        # Top-of-Hour code holds it to open the new hour.
        log(label="azuracast.crossfade", "Top-of-Hour ID due: no overlap; the next item waits for the outgoing item's last sample.")
        sequence([old.source, new.source])
    elsif azuracast.to_live() then
        # If going to the live show, play a simple sequence
        # fade out AutoDJ, do (almost) not fade in streamer
        log.info(label="azuracast.crossfade", "Fading to live...")
        sequence([
            fade.out(duration=settings.azuracast.default_fade(), old.source),
            fade.in(duration=settings.azuracast.default_fade(), new.source)
        ])
    elsif settings.azuracast.enable_crossfade() then
        if settings.azuracast.crossfade_type() == "smart" then
            log.info(label="azuracast.crossfade", "Smart crossfade...")
            cross.smart(
                old,
                new,
                high=settings.azuracast.crossfade_smart_high(),
                medium=settings.azuracast.crossfade_smart_medium(),
                margin=settings.azuracast.crossfade_smart_margin(),
                fade_in=settings.azuracast.default_fade(),
                fade_out=settings.azuracast.default_fade()
            )
        else
            log.info(label="azuracast.crossfade", "Simple crossfade...")
            cross.simple(
                old.source,
                new.source,
                fade_in=settings.azuracast.default_fade(),
                fade_out=settings.azuracast.default_fade()
            )
        end
    else
        # Otherwise, use a beautiful add
        log.info(label="azuracast.crossfade", "Add crossfade...")
        add(normalize=false, [
            fade.in(
                initial_metadata=new.metadata,
                duration=settings.azuracast.default_fade(),
                new.source
            ),
            fade.out(
                initial_metadata=old.metadata,
                duration=settings.azuracast.default_fade(),
                old.source
            )
        ])
    end
end

def azuracast.apply_crossfade(s) =
    # While the Top-of-Hour lane holds AutoDJ, the underlay plays a silent hold
    # track, and metadata replayed onto it carries the last song's
    # liq_cross_end_duration. cross cannot see a hold track's end coming, so it
    # buffered that many seconds of silence and the new hour opened ~6s late
    # (6pm-8pm 2026-09-24). Nothing seen during the hold gets a crossfade.
    s = metadata.map(
        id="autodj_hold_cross_reset",
        update=true,
        fun (_) ->
            if azuracast.autodj_hold() then
                [
                    ("liq_cross_end_duration", "0."),
                    ("liq_cross_start_duration", "0."),
                    ("liq_cross_max_start_duration", "0.")
                ]
            else
                []
            end,
        s
    )

    cross(
        duration=settings.azuracast.default_cross(),
        azuracast.live_aware_crossfade_impl,
        s
    )
end

#<-----
Feedback API
----->#

# Send metadata changes back to AzuraCast
def azuracast.send_feedback(m) =
    if (m["is_error_file"] != "true") then
        if (m["title"] != azuracast.last_title() or m["artist"] != azuracast.last_artist()) then
            azuracast.last_title := m["title"]
            azuracast.last_artist := m["artist"]

            # Only send some metadata to AzuraCast
            def fl(k, _) =
                tags = ["song_id", "media_id", "playlist_id", "sq_id", "artist", "title"]
                list.mem(k, tags)
            end

            feedback_meta = list.assoc.filter((fl), metadata.cover.remove(m))

            j = json()
            for item = list.iterator(feedback_meta) do
                let (tag, value) = item
                j.add(tag, value)
            end

            _ = azuracast.api_call(
                "feedback",
                json.stringify(compact=true, j)
            )
        end
    end
end

#<-----
Fallback
----->#

def azuracast.add_fallback(s) =
    error_file = single(id="error_jingle", "annotate:liq_disable_autocue=\"true\":#{settings.azuracast.fallback_path()}")

    def tag_error_file(_) =
        [("is_error_file", "true")]
    end
    error_file = metadata.map(tag_error_file, error_file)

    s = fallback(id="safe_fallback", track_sensitive = false, [s, error_file])
    s
end

def azuracast.handle_jingle_mode(s) =
    last_metadata = ref([])

    def handle_jingle_mode(m) =
        if (m["jingle_mode"] == "true") then
            last_metadata()
        else
            last_metadata.set(m)
            m
        end
    end

    s = metadata.map(update=false, strip=true, handle_jingle_mode, s)
    s
end

def azuracast.apply_amplify(s) = 
    if (settings.azuracast.apply_amplify()) then
        (amplify(1., s) : source)
    else
        s
    end
end

#<-----
Smart Ducking
----->#

# Ducks `music` under interrupting `voiceover` content using smooth_add.
# The music bed is lowered for the duration of the special source and then
# smoothly returns to full volume. This is a generic playout feature; it has
# no dependency on the Top-of-Hour Station ID engine.
def azuracast.duck(~id="duck", ~voiceover, music) =
    if settings.azuracast.smart_duck_enabled() then
        # This Liquidsoap version's smooth_add does not expose configurable
        # fade timing. smart_duck_delay is kept as an operator-facing reserve
        # for versions that add that capability.
        ducked = smooth_add(
            p=settings.azuracast.smart_duck_attenuation(),
            normal=music,
            special=voiceover
        )

        # smooth_add pads the voiceover lane with blank(), so the mix is ready
        # even when nothing plays: with the AutoDJ empty the air was silent
        # and the station fallback file could never take over (23:56:36 to
        # 23:59:29, Mon 2026-12-28). The mix stays on the air through a short
        # dry spell (the Top-of-Hour lane owns the last 30s before an ID) and
        # hands the air to the fallback once it has been dry longer.
        dry_since = ref(0.)
        def has_air() =
            if source.is_ready(music) or source.is_ready(voiceover) then
                dry_since := 0.
                true
            elsif dry_since() == 0. then
                dry_since := time()
                true
            else
                time() - dry_since() < settings.azuracast.dry_air_grace()
            end
        end
        source.available(id=id, ducked, has_air)
    else
        fallback(id=id, track_sensitive=false, [voiceover, music])
    end
end

#<-----
Debugging
----->#

def azuracast.log_meta(m) = 
    label="log_meta"
    l = list.sort.natural(metadata.cover.remove(m))
    list.iter(fun(v) -> log(level=4, label=label, "#{v}"), l)

    nowplaying = ref(m["artist"] ^ " - " ^ m["title"])

    if m["artist"] == "" then
        if string.contains(substring=" - ", m["title"]) then
            let (a, t) = string.split.first(separator=" - ", m["title"])
            nowplaying := a ^ " - " ^ t
        end
    end

    # show `liq_` & other metadata in level 3
    def fl(k, _) =
        tags = ["duration", "media_id", "replaygain_track_gain", "replaygain_reference_loudness"]
        string.contains(prefix="azuracast_", k) or string.contains(prefix="liq_", k) or list.mem(k, tags)
    end

    liq = list.assoc.filter((fl), l)
    list.iter(fun(v) -> log(level=3, label=label, "#{v}"), liq)
    log(level=3, label=label, "Now playing: #{nowplaying()}")
end