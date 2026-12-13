import AsyncStorage from "@react-native-async-storage/async-storage";
import * as DocumentPicker from "expo-document-picker";
import { fetch } from "expo/fetch";
import * as ImagePicker from "expo-image-picker";
import * as VideoThumbnails from "expo-video-thumbnails";
import React, { useEffect, useRef, useState } from "react";
import {
  ActivityIndicator,
  Alert,
  Animated,
  Image,
  KeyboardAvoidingView,
  Linking,
  Modal,
  PanResponder,
  Platform,
  ScrollView,
  Share,
  StyleSheet,
  Text,
  TextInput,
  TouchableOpacity,
  View,
} from "react-native";

const UPLOAD_URL = "https://datacommlab.com/scripts/bsve_upload.php";
const STATUS_URL = "https://datacommlab.com/scripts/bsve_status.php";

type LastVideo = { url: string; jobId: string };

// Opens the video if it is ready; otherwise says what is happening, so the
// user never lands on a bare "404 not found" page.
async function openVideoIfReady(video: LastVideo) {
  try {
    const res = await fetch(`${STATUS_URL}?job=${encodeURIComponent(video.jobId)}`);
    const info = await res.json();
    if (!info.ok) {
      Alert.alert("Video not found", "We could not find this video. Please make it again.");
      return;
    }
    if (info.status === "done") {
      Linking.openURL(info.url ?? video.url);
    } else if (info.status === "failed") {
      Alert.alert(
        "Editing failed",
        "Sorry — something went wrong while editing this video. Our team has been notified. Please try again, or contact support@datacommlab.com.",
      );
    } else {
      Alert.alert(
        "Still editing",
        info.status === "queued"
          ? "Your video is waiting its turn. This usually takes a few minutes, longer for many or long clips. Please check again shortly."
          : "Your video is being edited right now. This usually takes a few minutes, longer for many or long clips. Please check again shortly.",
      );
    }
  } catch {
    Alert.alert("Could not check", "Please check your internet connection and try again.");
  }
}

// --- Upload helpers ---
// Files go up one request each, streamed from disk by the native uploader.
// (Putting every file in one fetch() FormData makes the app build the whole
// multipart body in memory, which crashes the app on large videos.)
const fmtSize = (bytes?: number) =>
  bytes === undefined || bytes === null
    ? ""
    : bytes >= 1048576
      ? `${(bytes / 1048576).toFixed(1)} MB`
      : `${Math.max(1, Math.round(bytes / 1024))} KB`;

const fmtDur = (ms?: number) => {
  if (!ms) return "";
  const s = Math.round(ms / 1000);
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, "0")}`;
};

const fileNameFromUri = (uri: string) => {
  try {
    return decodeURIComponent(uri.split("?")[0].split("/").pop() || "file");
  } catch {
    return "file";
  }
};

const guessMime = (name: string, fallback: string) => {
  const ext = name.toLowerCase().split(".").pop() ?? "";
  const map: Record<string, string> = {
    mp4: "video/mp4", m4v: "video/mp4", mov: "video/quicktime", "3gp": "video/3gpp",
    mp3: "audio/mpeg", m4a: "audio/mp4", aac: "audio/aac", wav: "audio/wav",
    ogg: "audio/ogg", flac: "audio/flac",
  };
  return map[ext] ?? fallback;
};

// Small requests (no files): returns the server's JSON, or throws a readable error.
async function postFields(fields: Record<string, string>) {
  const form = new FormData();
  for (const [k, v] of Object.entries(fields)) form.append(k, v);
  const res = await fetch(UPLOAD_URL, { method: "POST", body: form });
  const text = await res.text();
  try {
    return JSON.parse(text);
  } catch {
    throw new Error(`The server sent an unexpected reply (HTTP ${res.status}).`);
  }
}

// One file, streamed from disk by React Native's own XMLHttpRequest (the same
// approach Blue Sky Post uses). expo/fetch can't do this: it loads every file
// fully into memory. Retries a couple of times on network trouble.
function sendFile(
  file: { uri: string; name: string; type: string },
  fields: Record<string, string>,
  onProgress: (fraction: number) => void,
): Promise<any> {
  return new Promise((resolve, reject) => {
    const form = new FormData();
    for (const [k, v] of Object.entries(fields)) form.append(k, v);
    form.append("file", file as any);

    const xhr = new XMLHttpRequest();
    xhr.open("POST", UPLOAD_URL);
    // No Content-Type: it must carry the multipart boundary, added automatically.
    xhr.setRequestHeader("X-Requested-With", "XMLHttpRequest");
    xhr.upload.onprogress = (e) => {
      if (e.lengthComputable && e.total > 0) onProgress(e.loaded / e.total);
    };
    xhr.onload = () => {
      try {
        resolve(JSON.parse(xhr.responseText));
      } catch {
        reject(
          new Error(
            xhr.status === 413
              ? "That file is larger than the server accepts."
              : `The server sent an unexpected reply (HTTP ${xhr.status}).`,
          ),
        );
      }
    };
    xhr.onerror = () => reject(new Error("network error"));
    xhr.ontimeout = () => reject(new Error("network timeout"));
    xhr.send(form);
  });
}

async function uploadOneFile(
  file: { uri: string; name: string; type: string },
  fields: Record<string, string>,
  onProgress: (fraction: number) => void,
) {
  let lastError: Error = new Error("Upload failed.");
  for (let attempt = 1; attempt <= 3; attempt++) {
    try {
      const json = await sendFile(file, fields, onProgress);
      if (!json.ok) throw Object.assign(new Error(json.error ?? "Upload failed."), { fatal: true });
      return;
    } catch (e) {
      lastError = e instanceof Error ? e : new Error("Upload failed.");
      // Retry only network trouble, never an answer from the server.
      if ((lastError as any).fatal || !/network/i.test(lastError.message)) break;
    }
  }
  throw lastError;
}

// --- Types ---
type Position = "top" | "bottom" | "left" | "right";

interface Clip {
  uri: string;
  name: string;
  text: string;
  position: Position;
  size?: number; // bytes, as reported by the picker
  durationMs?: number;
  // Transition into the NEXT clip (a TRANSITIONS key); unset = the default.
  transitionAfter?: string;
}

type Screen = "Main" | "Cover" | "Description" | "Profile" | "Arrange";

interface SoundTrack {
  uri: string;
  name: string;
  mimeType: string;
  size?: number;
}

interface Cover {
  title: string;
  subtitle: string;
}

interface Ending {
  message: string;
  credits: string;
  copyright: string;
  disclaimer: string;
}

interface Profile {
  fname: string;
  /** Optional. */
  mname: string;
  lname: string;
  /** Optional: Sr., Jr., I, II, III ... Helps tell apart customers who share a common name. */
  suffix: string;
  email: string;
  phone: string;
}

const NAME_SUFFIXES = ["Sr.", "Jr.", "I", "II", "III", "IV", "V"];

/** "Tony D Shen, Sr." for credits and copyright lines. */
const fullName = (p: Profile) => {
  const name = [p.fname, p.mname, p.lname]
    .map((x) => (x ?? "").trim())
    .filter(Boolean)
    .join(" ");
  const suffix = (p.suffix ?? "").trim();
  return suffix ? `${name}, ${suffix}` : name;
};

// Every transition the server can render (its BSVE_TRANSITIONS list), for each
// gap between clips. `wipeleft` is the default for any gap the user leaves alone.
const DEFAULT_TRANSITION = "wipeleft";
const TRANSITIONS: { key: string; label: string; icon: string }[] = [
  { key: "wipeleft", label: "Wipe →", icon: "▶" },
  { key: "wiperight", label: "Wipe ←", icon: "◀" },
  { key: "wipeup", label: "Wipe ↑", icon: "▲" },
  { key: "wipedown", label: "Wipe ↓", icon: "▼" },
  { key: "slideleft", label: "Slide →", icon: "⇨" },
  { key: "slideright", label: "Slide ←", icon: "⇦" },
  { key: "slideup", label: "Slide ↑", icon: "⇧" },
  { key: "slidedown", label: "Slide ↓", icon: "⇩" },
  { key: "smoothleft", label: "Smooth →", icon: "➜" },
  { key: "smoothright", label: "Smooth ←", icon: "⬅" },
  { key: "fade", label: "Fade", icon: "◑" },
  { key: "dissolve", label: "Dissolve", icon: "▒" },
  { key: "circleopen", label: "Circle open", icon: "◎" },
  { key: "circleclose", label: "Circle close", icon: "◉" },
  { key: "radial", label: "Radial", icon: "✱" },
];

const POSITIONS: Position[] = ["top", "bottom", "left", "right"];

const EMPTY_ENDING: Ending = {
  message: "Thanks for watching!",
  credits: "",
  copyright: "",
  disclaimer: "",
};

// --- Arrange: clips in one horizontal line ---
const TILE_W = 104;
const TILE_H = 132;
const GAP_W = 44; // the narrow space between two clips; tap it to pick a transition
const STRIDE = TILE_W + GAP_W;

// First-frame thumbnail of a video; null until it is ready (or if it fails).
function useVideoThumbnail(uri: string) {
  const [thumb, setThumb] = useState<string | null>(null);
  useEffect(() => {
    let cancelled = false;
    VideoThumbnails.getThumbnailAsync(uri, { time: 0 })
      .then((r) => !cancelled && setThumb(r.uri))
      .catch(() => {});
    return () => {
      cancelled = true;
    };
  }, [uri]);
  return thumb;
}

const transitionOf = (key?: string) =>
  TRANSITIONS.find((t) => t.key === (key || DEFAULT_TRANSITION)) ?? TRANSITIONS[0];

// One clip tile plus the narrow gap after it. Press and hold the tile, then
// drag it left or right. Tap the gap to choose the transition into the next clip.
function ArrangeUnit({
  clip,
  index,
  count,
  offset,
  dragging,
  selected,
  dragX,
  onDragStart,
  onDragMove,
  onDragEnd,
  onSelect,
  onPickGap,
}: {
  clip: Clip;
  index: number;
  count: number;
  offset: number;
  dragging: boolean;
  selected: boolean;
  dragX: Animated.Value;
  onDragStart: (index: number) => void;
  onDragMove: (dx: number) => void;
  onDragEnd: () => void;
  onSelect: (index: number) => void;
  onPickGap: (index: number) => void;
}) {
  const thumb = useVideoThumbnail(clip.uri);

  // The pan responder is created once, so it reads the latest props via a ref.
  const latest = useRef({ index, onDragStart, onDragMove, onDragEnd });
  latest.current = { index, onDragStart, onDragMove, onDragEnd };
  const armed = useRef(false); // set by the long press; lets the drag take over
  const granted = useRef(false);

  const finish = () => {
    if (!armed.current) return;
    armed.current = false;
    granted.current = false;
    latest.current.onDragEnd();
  };

  const responder = useRef(
    PanResponder.create({
      // Before the long press, never intercept: swipes scroll the strip.
      onMoveShouldSetPanResponderCapture: () => armed.current,
      onPanResponderGrant: () => {
        granted.current = true;
      },
      onPanResponderMove: (_, g) => latest.current.onDragMove(g.dx),
      onPanResponderRelease: finish,
      onPanResponderTerminate: finish,
      onPanResponderTerminationRequest: () => false,
    }),
  ).current;

  return (
    <Animated.View
      style={[
        styles.unit,
        dragging
          ? { zIndex: 10, transform: [{ translateX: dragX }, { scale: 1.06 }] }
          : { transform: [{ translateX: offset }] },
      ]}
      {...responder.panHandlers}
    >
      <TouchableOpacity
        activeOpacity={0.85}
        delayLongPress={300}
        onPress={() => onSelect(index)}
        onLongPress={() => {
          armed.current = true;
          granted.current = false;
          latest.current.onDragStart(latest.current.index);
        }}
        // Lifted without moving: drop it where it is.
        onPressOut={() => armed.current && !granted.current && finish()}
        style={[styles.tile, selected && styles.tileSelected]}
      >
        {thumb ? (
          <Image source={{ uri: thumb }} style={styles.tileImg} />
        ) : (
          <View style={[styles.tileImg, styles.tilePlain]}>
            <Text style={{ fontSize: 28 }}>🎬</Text>
          </View>
        )}
        <View style={styles.tileNum}>
          <Text style={styles.tileNumText}>{index + 1}</Text>
        </View>
        <Text style={styles.tileName} numberOfLines={1}>
          {clip.name}
        </Text>
      </TouchableOpacity>

      {index < count - 1 ? (
        <TouchableOpacity
          style={styles.gap}
          onPress={() => onPickGap(index)}
          disabled={dragging}
          accessibilityLabel={`Transition after clip ${index + 1}`}
        >
          <Text style={[styles.gapIcon, !clip.transitionAfter && styles.gapIconDefault]}>
            {transitionOf(clip.transitionAfter).icon}
          </Text>
        </TouchableOpacity>
      ) : (
        <View style={styles.gap} />
      )}
    </Animated.View>
  );
}

function ArrangeStrip({
  clips,
  selected,
  onSelect,
  onMove,
  onPickGap,
}: {
  clips: Clip[];
  selected: number | null;
  onSelect: (index: number | null) => void;
  onMove: (from: number, to: number) => void;
  onPickGap: (index: number) => void;
}) {
  const dragX = useRef(new Animated.Value(0)).current;
  // Ref for gesture callbacks (always current) + state for rendering.
  const dragRef = useRef<{ from: number; to: number } | null>(null);
  const [drag, setDrag] = useState<{ from: number; to: number } | null>(null);

  const onDragStart = (index: number) => {
    dragX.setValue(0);
    dragRef.current = { from: index, to: index };
    setDrag(dragRef.current);
    onSelect(index);
  };

  const onDragMove = (dx: number) => {
    const d = dragRef.current;
    if (!d) return;
    dragX.setValue(dx);
    const to = Math.max(0, Math.min(clips.length - 1, d.from + Math.round(dx / STRIDE)));
    if (to !== d.to) {
      dragRef.current = { from: d.from, to };
      setDrag(dragRef.current);
    }
  };

  const onDragEnd = () => {
    const d = dragRef.current;
    dragRef.current = null;
    setDrag(null);
    if (d && d.from !== d.to) {
      onMove(d.from, d.to);
      onSelect(d.to);
    }
  };

  // While dragging, the clips between the start and the target slide over.
  const offsetFor = (i: number) => {
    if (!drag || i === drag.from) return 0;
    if (drag.from < drag.to && i > drag.from && i <= drag.to) return -STRIDE;
    if (drag.from > drag.to && i >= drag.to && i < drag.from) return STRIDE;
    return 0;
  };

  return (
    <ScrollView
      horizontal
      scrollEnabled={!drag}
      showsHorizontalScrollIndicator
      style={styles.strip}
      contentContainerStyle={styles.stripContent}
    >
      {clips.map((clip, i) => (
        <ArrangeUnit
          key={`${clip.uri}-${i}`}
          clip={clip}
          index={i}
          count={clips.length}
          offset={offsetFor(i)}
          dragging={drag?.from === i}
          selected={selected === i}
          dragX={dragX}
          onDragStart={onDragStart}
          onDragMove={onDragMove}
          onDragEnd={onDragEnd}
          onSelect={onSelect}
          onPickGap={onPickGap}
        />
      ))}
    </ScrollView>
  );
}

// Chooser for the transition between two clips.
function TransitionPicker({
  visible,
  current,
  title,
  onPick,
  onClose,
}: {
  visible: boolean;
  current?: string;
  title: string;
  onPick: (key: string) => void;
  onClose: () => void;
}) {
  const active = current || DEFAULT_TRANSITION;
  return (
    <Modal visible={visible} transparent animationType="fade" onRequestClose={onClose}>
      <TouchableOpacity style={styles.modalBackdrop} activeOpacity={1} onPress={onClose}>
        <View style={styles.modalCard}>
          <Text style={styles.section}>{title}</Text>
          <ScrollView style={styles.pickList}>
          {TRANSITIONS.map((t) => (
            <TouchableOpacity
              key={t.key}
              style={[styles.pickRow, active === t.key && styles.pickRowSelected]}
              onPress={() => onPick(t.key)}
            >
              <Text style={styles.pickIcon}>{t.icon}</Text>
              <Text style={styles.pickLabel}>{t.label}</Text>
              {active === t.key && <Text style={styles.pickCheck}>✓</Text>}
            </TouchableOpacity>
          ))}
          </ScrollView>
        </View>
      </TouchableOpacity>
    </Modal>
  );
}

export default function BlueSkyVideoEditor() {
  const [screen, setScreen] = useState<Screen>("Main");
  const [projectTitle, setProjectTitle] = useState("");
  const [description, setDescription] = useState("");
  const [clips, setClips] = useState<Clip[]>([]);
  const [selectedClip, setSelectedClip] = useState<number | null>(null);
  const [gapPicker, setGapPicker] = useState<number | null>(null);
  const [soundTrack, setSoundTrack] = useState<SoundTrack | null>(null);
  const [cover, setCover] = useState<Cover>({ title: "", subtitle: "" });
  const [ending, setEnding] = useState<Ending>(EMPTY_ENDING);
  const [profile, setProfile] = useState<Profile>({
    fname: "",
    mname: "",
    lname: "",
    suffix: "",
    email: "",
    phone: "",
  });
  const [uploading, setUploading] = useState(false);
  const [progress, setProgress] = useState("");
  const [loaded, setLoaded] = useState(false);
  const [lastVideoUrl, setLastVideoUrl] = useState<LastVideo | null>(null);

  // Restore the profile and any work in progress on startup.
  useEffect(() => {
    (async () => {
      const savedVideo = await AsyncStorage.getItem("@last_video");
      if (savedVideo) setLastVideoUrl(JSON.parse(savedVideo));
      const savedProfile = await AsyncStorage.getItem("@user_profile");
      const savedDraft = await AsyncStorage.getItem("@bsve_draft");
      // Profiles saved by older versions have no middle name or suffix.
      if (savedProfile) setProfile((p) => ({ ...p, ...JSON.parse(savedProfile) }));
      if (savedDraft) {
        const d = JSON.parse(savedDraft);
        setProjectTitle(d.projectTitle ?? "");
        setDescription(d.description ?? "");
        setClips(d.clips ?? []);
        setSoundTrack(d.soundTrack ?? null);
        setCover(d.cover ?? { title: "", subtitle: "" });
        setEnding(d.ending ?? EMPTY_ENDING);
      }
      setLoaded(true);
    })();
  }, []);

  // Persist the draft so the user never loses work between app launches.
  useEffect(() => {
    if (!loaded) return;
    AsyncStorage.setItem(
      "@bsve_draft",
      JSON.stringify({
        projectTitle,
        description,
        clips,
        soundTrack,
        cover,
        ending,
      }),
    );
  }, [loaded, projectTitle, description, clips, soundTrack, cover, ending]);

  const saveProfile = async (next: Profile) => {
    setProfile(next);
    await AsyncStorage.setItem("@user_profile", JSON.stringify(next));
  };

  // --- Pickers ---
  const addClips = async () => {
    const perm = await ImagePicker.requestMediaLibraryPermissionsAsync();
    if (!perm.granted) {
      Alert.alert(
        "Permission needed",
        "Allow access to your videos so they can be added to the project.",
      );
      return;
    }
    const result = await ImagePicker.launchImageLibraryAsync({
      mediaTypes: ["videos"],
      allowsMultipleSelection: true,
      quality: 1,
      // Android's newer Photo Picker hides real file names (they come back as
      // numbers such as "4088.mp4"). The legacy picker reports the real name.
      legacy: true,
    });
    if (result.canceled) return;

    const added: Clip[] = result.assets.map((a) => ({
      uri: a.uri,
      // The file name the user picked (falls back to the name in the path).
      name: a.fileName || fileNameFromUri(a.uri),
      text: "",
      position: "bottom",
      size: a.fileSize,
      durationMs: a.duration ?? undefined,
    }));
    setClips((prev) => [...prev, ...added]);
  };

  const addSoundTrack = async () => {
    // The document picker reports the file's real display name (the other
    // pickers only give an id such as "video:4084"), and copies the file into
    // the app's cache so it can be streamed up. Audio files, or video files
    // the user wants the sound from.
    try {
      const result = await DocumentPicker.getDocumentAsync({
        type: ["audio/*", "video/*"],
        copyToCacheDirectory: true,
      });
      if (result.canceled) return;
      const a = result.assets[0];
      setSoundTrack({
        uri: a.uri,
        name: a.name,
        mimeType: a.mimeType ?? "",
        size: a.size ?? undefined,
      });
    } catch (e: unknown) {
      Alert.alert(
        "Could not add sound",
        e instanceof Error ? e.message : "Please try another file.",
      );
    }
  };

  const updateClip = (index: number, patch: Partial<Clip>) =>
    setClips((prev) =>
      prev.map((c, i) => (i === index ? { ...c, ...patch } : c)),
    );

  const removeClip = (index: number) =>
    setClips((prev) => prev.filter((_, i) => i !== index));

  const moveClipTo = (from: number, to: number) =>
    setClips((prev) => {
      if (to < 0 || to >= prev.length || from === to) return prev;
      const next = [...prev];
      const [moved] = next.splice(from, 1);
      next.splice(to, 0, moved);
      return next;
    });

  // Sound button: pick a track straight away; if one is already chosen, offer
  // to replace or remove it.
  const onSoundPress = () => {
    if (!soundTrack) {
      addSoundTrack();
      return;
    }
    Alert.alert("Sound track", `♪ ${soundTrack.name}`, [
      { text: "Replace", onPress: addSoundTrack },
      { text: "Remove", style: "destructive", onPress: () => setSoundTrack(null) },
      { text: "Cancel", style: "cancel" },
    ]);
  };

  const openArrange = () => {
    if (clips.length < 2) {
      Alert.alert("Add more videos", "Add at least two videos to arrange them and choose transitions.");
      return;
    }
    setSelectedClip(null);
    setScreen("Arrange");
  };

  // --- Submit ---
  // Only registered users can make videos; unregistered users get a link to register.
  const askToRegister = (registerUrl: string) =>
    Alert.alert(
      "Registration Required",
      `Please register with Blue Sky Video Editor first. Use the same email as in your profile (${profile.email.trim()}).`,
      [
        { text: "Cancel", style: "cancel" },
        { text: "Register", onPress: () => Linking.openURL(registerUrl) },
      ],
    );

  const handleDone = async () => {
    if (clips.length === 0) {
      Alert.alert("No videos yet", "Add at least one video clip first.");
      return;
    }
    if (!profile.fname.trim() || !profile.email.trim()) {
      Alert.alert(
        "Profile incomplete",
        "Enter your first name and email in Profile. Your name and email are used to contact you about your video.",
      );
      setScreen("Profile");
      return;
    }

    setUploading(true);
    try {
      // Check registration first, so large files aren't sent for nothing.
      const check = new FormData();
      check.append("action", "check_user");
      check.append("fname", profile.fname);
      check.append("mname", profile.mname);
      check.append("lname", profile.lname);
      check.append("suffix", profile.suffix);
      check.append("email", profile.email.trim());
      check.append("phone", profile.phone);
      const checkRes = await fetch(UPLOAD_URL, { method: "POST", body: check });
      const checked = await checkRes.json();
      if (!checked.ok) throw new Error(checked.error ?? "Could not check your registration.");
      if (!checked.registered) {
        askToRegister(checked.register_url);
        return;
      }

      // Step 1: create the job (text only; no files yet).
      const fields: Record<string, string> = {
        action: "start",
        project_title: projectTitle,
        transition: DEFAULT_TRANSITION,
        project_description: description,
        // Cover and ending default to sensible values so the user can just accept them.
        cover_title: cover.title.trim() || projectTitle,
        cover_subtitle: cover.subtitle,
        ending_message: ending.message.trim() || "Thanks for watching!",
        ending_credits:
          ending.credits.trim() || fullName(profile),
        ending_copyright:
          ending.copyright.trim() ||
          `© ${new Date().getFullYear()} ${fullName(profile)}`.trim(),
        ending_disclaimer: ending.disclaimer,
        fname: profile.fname,
        mname: profile.mname,
        lname: profile.lname,
        suffix: profile.suffix,
        email: profile.email.trim(),
        phone: profile.phone,
        clip_count: String(clips.length),
        has_soundtrack: soundTrack ? "1" : "0",
      };
      clips.forEach((clip, i) => {
        fields[`clip_name_${i}`] = clip.name;
        fields[`clip_text_${i}`] = clip.text;
        fields[`clip_pos_${i}`] = clip.position;
        fields[`clip_transition_${i}`] = clip.transitionAfter ?? "";
      });

      setProgress("Starting…");
      const started = await postFields(fields);
      if (!started.ok) {
        if (started.registered === false && started.register_url) {
          askToRegister(started.register_url);
          return;
        }
        throw new Error(started.error ?? "Could not start the upload.");
      }
      const auth = { job_id: String(started.job_id), token: String(started.token) };

      // Step 2: each file in its own streamed request.
      const total = clips.length + (soundTrack ? 1 : 0);
      for (let i = 0; i < clips.length; i++) {
        const clip = clips[i];
        const label = `Uploading ${i + 1} of ${total}: ${clip.name}`;
        setProgress(label);
        try {
          await uploadOneFile(
            { uri: clip.uri, name: clip.name, type: guessMime(clip.name, "video/mp4") },
            { action: "file", kind: "clip", index: String(i), name: clip.name, ...auth },
            (f) => setProgress(`${label} — ${Math.round(f * 100)}%`),
          );
        } catch (e) {
          throw new Error(`${clip.name}: ${e instanceof Error ? e.message : "upload failed"}`);
        }
      }
      if (soundTrack) {
        const label = `Uploading ${total} of ${total}: ${soundTrack.name}`;
        setProgress(label);
        try {
          await uploadOneFile(
            {
              uri: soundTrack.uri,
              name: soundTrack.name,
              type: soundTrack.mimeType || guessMime(soundTrack.name, "audio/mpeg"),
            },
            { action: "file", kind: "sound", index: "0", name: soundTrack.name, ...auth },
            (f) => setProgress(`${label} — ${Math.round(f * 100)}%`),
          );
        } catch (e) {
          throw new Error(`${soundTrack.name}: ${e instanceof Error ? e.message : "upload failed"}`);
        }
      }

      // Step 3: tell the server everything arrived, so it can start editing.
      setProgress("Finishing…");
      const result = await postFields({ action: "finish", ...auth });
      if (!result.ok) throw new Error(result.error ?? "Could not finish the upload.");

      const url: string = result.url;
      const video: LastVideo = { url, jobId: String(result.job_id) };
      setLastVideoUrl(video);
      AsyncStorage.setItem("@last_video", JSON.stringify(video));

      Alert.alert(
        result.action === "updated" ? "Project updated!" : "Uploaded!",
        (result.action === "updated"
          ? "Your project with this title is being re-edited. Its link stays the same, and shows the new video once editing finishes.\n\n"
          : "")
          + "Your video is being edited. Its link is:\n\n"
          + `${url}\n\n`
          + "The link will work once editing is finished — usually a few "
          + "minutes, but longer if you added many or long clips. Tap "
          + "Check / open to see whether it is ready.",
        [
          { text: "Check / open", onPress: () => openVideoIfReady(video) },
          { text: "Share link", onPress: () => Share.share({ message: url }) },
          { text: "Done", style: "cancel" },
        ],
      );
    } catch (e: unknown) {
      Alert.alert(
        "Upload failed",
        e instanceof Error ? e.message : "Something went wrong.",
      );
    } finally {
      setUploading(false);
      setProgress("");
    }
  };

  // --- Views ---
  // One bar of text buttons: +Video, Sound, Cover, Description, Arrange, Profile.
  const renderToolbar = () => (
    <View style={styles.toolbar}>
      <TouchableOpacity style={styles.toolBtn} onPress={addClips}>
        <Text style={styles.toolBtnText}>+ Video</Text>
      </TouchableOpacity>
      <TouchableOpacity style={styles.toolBtn} onPress={onSoundPress}>
        <Text style={styles.toolBtnText}>Sound{soundTrack ? " ✓" : ""}</Text>
      </TouchableOpacity>
      <TouchableOpacity style={styles.toolBtn} onPress={() => setScreen("Cover")}>
        <Text style={styles.toolBtnText}>Cover</Text>
      </TouchableOpacity>
      <TouchableOpacity style={styles.toolBtn} onPress={() => setScreen("Description")}>
        <Text style={styles.toolBtnText}>Description{description.trim() ? " ✓" : ""}</Text>
      </TouchableOpacity>
      <TouchableOpacity style={styles.toolBtn} onPress={openArrange}>
        <Text style={styles.toolBtnText}>Arrange</Text>
      </TouchableOpacity>
      <TouchableOpacity style={styles.toolBtn} onPress={() => setScreen("Profile")}>
        <Text style={styles.toolBtnText}>Profile</Text>
      </TouchableOpacity>
    </View>
  );

  // Header for the screens that open from the toolbar.
  const renderBack = (title: string) => (
    <View style={styles.backBar}>
      <TouchableOpacity onPress={() => setScreen("Main")}>
        <Text style={styles.backBtn}>← Back</Text>
      </TouchableOpacity>
      <Text style={styles.backTitle}>{title}</Text>
    </View>
  );

  const renderMain = () => (
    <ScrollView style={styles.content} keyboardShouldPersistTaps="handled">
      <Text style={styles.label}>Project title</Text>
      <TextInput
        style={styles.input}
        placeholder="My trip to the coast"
        value={projectTitle}
        onChangeText={setProjectTitle}
      />
      <Text style={styles.hint}>
        A new title starts a new project. Using the title of one of your
        earlier projects replaces that video, and its link stays the same.
      </Text>

      {renderToolbar()}

      {soundTrack && (
        <Text style={styles.soundLine} numberOfLines={2}>
          ♪ {soundTrack.name}
          {soundTrack.size ? ` · ${fmtSize(soundTrack.size)}` : ""}
        </Text>
      )}

      {clips.length === 0 && (
        <Text style={styles.hint}>
          Tap + Video to add the videos you want in your movie. They play in the
          order shown here; use Arrange to change the order and choose
          transitions.
        </Text>
      )}

      {clips.map((clip, i) => (
        <View key={`${clip.uri}-${i}`} style={styles.card}>
          <View style={styles.cardHeader}>
            <Text style={styles.cardTitle} numberOfLines={2}>
              {i + 1}. {clip.name}
            </Text>
            <View style={styles.row}>
              <TouchableOpacity onPress={() => moveClipTo(i, i - 1)}>
                <Text style={styles.iconBtn}>↑</Text>
              </TouchableOpacity>
              <TouchableOpacity onPress={() => moveClipTo(i, i + 1)}>
                <Text style={styles.iconBtn}>↓</Text>
              </TouchableOpacity>
              <TouchableOpacity onPress={() => removeClip(i)}>
                <Text style={[styles.iconBtn, styles.deleteBtn]}>✕</Text>
              </TouchableOpacity>
            </View>
          </View>

          <Text style={styles.fileMeta} numberOfLines={1}>
            {[fmtSize(clip.size), fmtDur(clip.durationMs)].filter(Boolean).join(" · ")}
          </Text>

          <TextInput
            style={styles.input}
            placeholder="Text to show on this clip"
            value={clip.text}
            onChangeText={(text) => updateClip(i, { text })}
          />

          <Text style={styles.label}>Text position</Text>
          <View style={styles.chipRow}>
            {POSITIONS.map((pos) => (
              <TouchableOpacity
                key={pos}
                style={[
                  styles.chip,
                  clip.position === pos && styles.chipSelected,
                ]}
                onPress={() => updateClip(i, { position: pos })}
              >
                <Text
                  style={[
                    styles.chipText,
                    clip.position === pos && styles.chipTextSelected,
                  ]}
                >
                  {pos}
                </Text>
              </TouchableOpacity>
            ))}
          </View>
        </View>
      ))}
    </ScrollView>
  );

  const renderDescription = () => (
    <ScrollView style={styles.content} keyboardShouldPersistTaps="handled">
      <Text style={styles.hint}>
        Describe your project in a few sentences. This helps us write a better
        cover and wording for your video. It does not appear word for word.
      </Text>
      <TextInput
        style={[styles.input, styles.multiline, { height: 160 }]}
        placeholder="e.g. A weekend trip to the coast with my family"
        multiline
        maxLength={1000}
        value={description}
        onChangeText={setDescription}
      />
    </ScrollView>
  );

  // Horizontal timeline: clips in one line, a narrow gap between each pair.
  const renderArrange = () => (
    <View style={styles.content}>
      <Text style={styles.hint}>
        Your clips play left to right. Press and hold a clip, then drag it left
        or right to move it. Tap the space between two clips to choose the
        transition.
      </Text>
      <ArrangeStrip
        clips={clips}
        selected={selectedClip}
        onSelect={setSelectedClip}
        onMove={moveClipTo}
        onPickGap={setGapPicker}
      />
      {selectedClip !== null && clips[selectedClip] && (
        <View style={styles.moveRow}>
          <TouchableOpacity
            style={styles.addBtn}
            disabled={selectedClip === 0}
            onPress={() => {
              moveClipTo(selectedClip, selectedClip - 1);
              setSelectedClip(selectedClip - 1);
            }}
          >
            <Text style={[styles.addBtnText, selectedClip === 0 && styles.disabledText]}>
              ◀ Move left
            </Text>
          </TouchableOpacity>
          <Text style={styles.moveLabel}>Clip {selectedClip + 1}</Text>
          <TouchableOpacity
            style={styles.addBtn}
            disabled={selectedClip === clips.length - 1}
            onPress={() => {
              moveClipTo(selectedClip, selectedClip + 1);
              setSelectedClip(selectedClip + 1);
            }}
          >
            <Text
              style={[styles.addBtnText, selectedClip === clips.length - 1 && styles.disabledText]}
            >
              Move right ▶
            </Text>
          </TouchableOpacity>
        </View>
      )}
    </View>
  );

  const renderCover = () => (
    <ScrollView style={styles.content}>
      <Text style={styles.section}>Cover</Text>
      <Text style={styles.hint}>Shown at the start of your video.</Text>

      <Text style={styles.label}>Cover title</Text>
      <TextInput
        style={styles.input}
        placeholder={projectTitle || "My video"}
        value={cover.title}
        onChangeText={(title) => setCover({ ...cover, title })}
      />

      <Text style={styles.label}>Cover subtitle</Text>
      <TextInput
        style={styles.input}
        placeholder="Summer 2026"
        value={cover.subtitle}
        onChangeText={(subtitle) => setCover({ ...cover, subtitle })}
      />

      <Text style={styles.section}>Ending</Text>
      <Text style={styles.hint}>Shown at the end of your video.</Text>

      <Text style={styles.label}>Closing message</Text>
      <TextInput
        style={styles.input}
        placeholder="Thanks for watching!"
        value={ending.message}
        onChangeText={(message) => setEnding({ ...ending, message })}
      />

      <Text style={styles.label}>Credits</Text>
      <TextInput
        style={styles.input}
        placeholder={fullName(profile) || "Your name"}
        value={ending.credits}
        onChangeText={(credits) => setEnding({ ...ending, credits })}
      />

      <Text style={styles.label}>Copyright</Text>
      <TextInput
        style={styles.input}
        placeholder={`© ${new Date().getFullYear()} ${fullName(profile)}`.trim()}
        value={ending.copyright}
        onChangeText={(copyright) => setEnding({ ...ending, copyright })}
      />

      <Text style={styles.label}>Disclaimer (optional)</Text>
      <TextInput
        style={[styles.input, styles.multiline]}
        placeholder="Any disclaimer you want to include"
        multiline
        value={ending.disclaimer}
        onChangeText={(disclaimer) => setEnding({ ...ending, disclaimer })}
      />
    </ScrollView>
  );

  const renderProfile = () => (
    <ScrollView style={styles.content}>
      <Text style={styles.section}>Your profile</Text>
      <Text style={styles.hint}>
        Your name and email are required so we can contact you about your
        video. The video link is shown in the app after you upload.
      </Text>

      <Text style={styles.label}>First name *</Text>
      <TextInput
        style={styles.input}
        value={profile.fname}
        onChangeText={(fname) => saveProfile({ ...profile, fname })}
      />

      <Text style={styles.label}>Middle name (optional)</Text>
      <TextInput
        style={styles.input}
        value={profile.mname}
        onChangeText={(mname) => saveProfile({ ...profile, mname })}
      />

      <Text style={styles.label}>Last name</Text>
      <TextInput
        style={styles.input}
        value={profile.lname}
        onChangeText={(lname) => saveProfile({ ...profile, lname })}
      />

      <Text style={styles.label}>Suffix (optional)</Text>
      <TextInput
        style={styles.input}
        maxLength={20}
        placeholder="Sr., Jr., I, II, III …"
        value={profile.suffix}
        onChangeText={(suffix) => saveProfile({ ...profile, suffix })}
      />
      <View style={{ flexDirection: "row", flexWrap: "wrap", gap: 8, marginTop: 6 }}>
        {NAME_SUFFIXES.map((x) => (
          <TouchableOpacity
            key={x}
            onPress={() => saveProfile({ ...profile, suffix: profile.suffix === x ? "" : x })}
            style={{
              paddingHorizontal: 12,
              paddingVertical: 6,
              borderRadius: 14,
              borderWidth: 1,
              borderColor: "#007bff",
              backgroundColor: profile.suffix === x ? "#007bff" : "#fff",
            }}
          >
            <Text style={{ color: profile.suffix === x ? "#fff" : "#007bff" }}>{x}</Text>
          </TouchableOpacity>
        ))}
      </View>
      <Text style={styles.hint}>
        Middle name and suffix help tell apart customers who share a common
        name.
      </Text>

      <Text style={styles.label}>Email *</Text>
      <TextInput
        style={styles.input}
        autoCapitalize="none"
        keyboardType="email-address"
        value={profile.email}
        onChangeText={(email) => saveProfile({ ...profile, email })}
      />

      <Text style={styles.label}>Phone</Text>
      <TextInput
        style={styles.input}
        keyboardType="phone-pad"
        value={profile.phone}
        onChangeText={(phone) => saveProfile({ ...profile, phone })}
      />
    </ScrollView>
  );

  return (
    <KeyboardAvoidingView
      style={styles.container}
      behavior={Platform.OS === "ios" ? "padding" : undefined}
    >
      <View style={styles.header}>
        <Text style={styles.headerTitle}>Blue Sky Video Editor</Text>
        <Text style={styles.headerSub}>
          {clips.length} clip{clips.length === 1 ? "" : "s"}
        </Text>
      </View>

      {screen === "Main" && renderMain()}
      {screen === "Arrange" && (
        <>
          {renderBack("Arrange")}
          {renderArrange()}
        </>
      )}
      {screen === "Cover" && (
        <>
          {renderBack("Cover")}
          {renderCover()}
        </>
      )}
      {screen === "Description" && (
        <>
          {renderBack("Description")}
          {renderDescription()}
        </>
      )}
      {screen === "Profile" && (
        <>
          {renderBack("Profile")}
          {renderProfile()}
        </>
      )}

      <TransitionPicker
        visible={gapPicker !== null}
        title={
          gapPicker !== null
            ? `Transition: clip ${gapPicker + 1} → clip ${gapPicker + 2}`
            : ""
        }
        current={gapPicker !== null ? clips[gapPicker]?.transitionAfter : undefined}
        onPick={(key) => {
          if (gapPicker !== null) updateClip(gapPicker, { transitionAfter: key });
          setGapPicker(null);
        }}
        onClose={() => setGapPicker(null)}
      />

      {(screen === "Main" || screen === "Arrange") && lastVideoUrl && (
        <TouchableOpacity onPress={() => openVideoIfReady(lastVideoUrl)}>
          <Text style={styles.lastLink}>
            Your last video — tap to check or open: {lastVideoUrl.url}
          </Text>
        </TouchableOpacity>
      )}

      {(screen === "Main" || screen === "Arrange") && (
      <TouchableOpacity
        style={[styles.doneBtn, uploading && styles.doneBtnDisabled]}
        onPress={handleDone}
        disabled={uploading}
      >
        {uploading ? (
          <View style={styles.progressRow}>
            <ActivityIndicator color="#fff" />
            <Text style={styles.progressText} numberOfLines={2}>
              {progress}
            </Text>
          </View>
        ) : (
          <Text style={styles.doneBtnText}>Done — make my video</Text>
        )}
      </TouchableOpacity>
      )}

    </KeyboardAvoidingView>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1, backgroundColor: "#f5f7fa" },
  header: {
    backgroundColor: "#1976d2",
    paddingTop: 56,
    paddingBottom: 16,
    paddingHorizontal: 16,
  },
  headerTitle: { color: "#fff", fontSize: 20, fontWeight: "700" },
  headerSub: { color: "#cfe3f7", fontSize: 13, marginTop: 2 },
  content: { flex: 1, padding: 16 },
  section: {
    fontSize: 17,
    fontWeight: "700",
    color: "#123",
    marginTop: 20,
    marginBottom: 6,
  },
  sectionHeader: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
  },
  label: { fontSize: 13, color: "#5a6672", marginTop: 10, marginBottom: 4 },
  hint: { fontSize: 13, color: "#78868f", marginBottom: 10, lineHeight: 18 },
  input: {
    backgroundColor: "#fff",
    borderWidth: 1,
    borderColor: "#dce3ea",
    borderRadius: 8,
    paddingHorizontal: 12,
    paddingVertical: 10,
    fontSize: 15,
  },
  multiline: { height: 80, textAlignVertical: "top" },
  card: {
    backgroundColor: "#fff",
    borderRadius: 10,
    padding: 12,
    marginTop: 12,
    borderWidth: 1,
    borderColor: "#e6ebf0",
  },
  cardHeader: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
    marginBottom: 8,
  },
  cardTitle: { flex: 1, fontWeight: "600", color: "#123", marginRight: 8 },
  row: { flexDirection: "row", alignItems: "center" },
  iconBtn: { fontSize: 18, paddingHorizontal: 8, color: "#1976d2" },
  deleteBtn: { color: "#d33" },
  addBtn: {
    backgroundColor: "#e3f0fb",
    borderRadius: 8,
    paddingVertical: 10,
    paddingHorizontal: 14,
    alignSelf: "flex-start",
    marginTop: 10,
  },
  addBtnText: { color: "#1976d2", fontWeight: "600" },
  chipRow: { flexDirection: "row", flexWrap: "wrap", marginTop: 4 },
  chip: {
    borderWidth: 1,
    borderColor: "#c8d4de",
    borderRadius: 16,
    paddingVertical: 6,
    paddingHorizontal: 12,
    marginRight: 8,
    marginBottom: 8,
    backgroundColor: "#fff",
  },
  chipSelected: { backgroundColor: "#1976d2", borderColor: "#1976d2" },
  chipText: { color: "#4a5b68", fontSize: 13 },
  chipTextSelected: { color: "#fff", fontWeight: "600" },
  lastLink: {
    color: "#1976d2",
    fontSize: 12,
    textDecorationLine: "underline",
    marginHorizontal: 16,
    marginTop: 8,
  },
  toolbar: {
    flexDirection: "row",
    flexWrap: "wrap",
    marginTop: 4,
    marginBottom: 6,
  },
  toolBtn: {
    backgroundColor: "#e3f0fb",
    borderRadius: 8,
    paddingVertical: 9,
    paddingHorizontal: 11,
    marginRight: 6,
    marginBottom: 6,
  },
  toolBtnText: { color: "#1976d2", fontWeight: "700", fontSize: 14 },
  soundLine: { color: "#5a6672", fontSize: 13, marginBottom: 6 },
  backBar: {
    flexDirection: "row",
    alignItems: "center",
    paddingHorizontal: 16,
    paddingVertical: 10,
    backgroundColor: "#fff",
    borderBottomWidth: 1,
    borderBottomColor: "#e6ebf0",
  },
  backBtn: { color: "#1976d2", fontWeight: "700", fontSize: 15, marginRight: 16 },
  backTitle: { fontSize: 16, fontWeight: "700", color: "#123" },
  strip: { flexGrow: 0, marginTop: 6 },
  stripContent: { paddingVertical: 14, paddingHorizontal: 4, alignItems: "flex-start" },
  unit: { flexDirection: "row", alignItems: "center", width: STRIDE },
  tile: {
    width: TILE_W,
    height: TILE_H,
    borderRadius: 10,
    backgroundColor: "#fff",
    borderWidth: 2,
    borderColor: "#e6ebf0",
    overflow: "hidden",
  },
  tileSelected: { borderColor: "#1976d2" },
  tileImg: { width: "100%", height: 90 },
  tilePlain: { backgroundColor: "#dfe7ee", alignItems: "center", justifyContent: "center" },
  tileNum: {
    position: "absolute",
    top: 4,
    left: 4,
    backgroundColor: "#1976d2",
    borderRadius: 10,
    minWidth: 20,
    height: 20,
    alignItems: "center",
    justifyContent: "center",
  },
  tileNumText: { color: "#fff", fontSize: 12, fontWeight: "700" },
  tileName: { fontSize: 11, color: "#5a6672", paddingHorizontal: 5, paddingTop: 4 },
  gap: {
    width: GAP_W,
    height: TILE_H,
    alignItems: "center",
    justifyContent: "center",
  },
  gapIcon: { fontSize: 20, color: "#1976d2" },
  gapIconDefault: { color: "#9db3c7" },
  moveRow: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
    marginTop: 8,
  },
  moveLabel: { color: "#5a6672", fontWeight: "600" },
  disabledText: { color: "#b0bcc7" },
  modalBackdrop: {
    flex: 1,
    backgroundColor: "rgba(0,0,0,0.4)",
    justifyContent: "center",
    padding: 24,
  },
  modalCard: { backgroundColor: "#fff", borderRadius: 12, padding: 16 },
  pickList: { maxHeight: 420 },
  pickRow: {
    flexDirection: "row",
    alignItems: "center",
    paddingVertical: 12,
    paddingHorizontal: 10,
    borderRadius: 8,
  },
  pickRowSelected: { backgroundColor: "#e3f0fb" },
  pickIcon: { fontSize: 20, width: 34, color: "#1976d2" },
  pickLabel: { flex: 1, fontSize: 16, color: "#123" },
  pickCheck: { color: "#1976d2", fontSize: 18, fontWeight: "700" },
  progressRow: { flexDirection: "row", alignItems: "center", paddingHorizontal: 12 },
  progressText: { color: "#fff", marginLeft: 10, flexShrink: 1, fontSize: 13 },
  fileMeta: { fontSize: 12, color: "#78868f", marginBottom: 8 },
  doneBtn: {
    backgroundColor: "#1976d2",
    margin: 16,
    borderRadius: 10,
    paddingVertical: 15,
    alignItems: "center",
  },
  doneBtnDisabled: { backgroundColor: "#8fb8dd" },
  doneBtnText: { color: "#fff", fontSize: 16, fontWeight: "700" },
  tab: { flex: 1, alignItems: "center", paddingVertical: 12 },
});
