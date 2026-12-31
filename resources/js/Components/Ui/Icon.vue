<script>
/* One warning per unknown name for the whole page, shared by every Icon. */
const WARNED = new Set();
</script>

<script setup>
/**
 * Ui/Icon — the app's single icon entry point (DESIGN_frontend_port.md §A5).
 *
 * Wraps lucide-vue-next behind the mockups' 38-name kebab vocabulary
 * (mockups/assets/js/icons.js) — that vocabulary is the app contract;
 * lucide is an implementation detail. An unknown name draws `info` and, in
 * development, logs a console warning that names it, so a typo is seen.
 *
 * - `label` set   → role="img" + aria-label (meaningful icon)
 * - `label` unset → aria-hidden (decorative icon)
 * - Directional glyphs get .icon--directional so [dir="rtl"] flips them
 *   (never mirror search/settings/logos/clocks).
 */
import { computed } from 'vue';
import {
    ArrowDown,
    ArrowLeft,
    ArrowRight,
    ArrowUp,
    Award,
    Bell,
    BookOpen,
    Briefcase,
    Building,
    ChartNoAxesColumnIncreasing,
    Check,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    Clock,
    Copy,
    Film,
    Folder,
    ExternalLink,
    FileText,
    Flag,
    Globe,
    GraduationCap,
    GripVertical,
    Home,
    Image as ImageGlyph,
    KeyRound,
    Info,
    Landmark,
    Languages,
    ListChecks,
    Lock,
    LogOut,
    Mail,
    Map,
    MapPin,
    Menu,
    MessageSquare,
    Music,
    Minus,
    Play,
    Plus,
    RefreshCw,
    BatteryMedium,
    EthernetPort,
    Wifi,
    WifiOff,
    Moon,
    Scale,
    Search,
    Settings as Gear,
    Server,
    Shield,
    SlidersHorizontal,
    Sparkles,
    TriangleAlert,
    User,
    Users,
    Vote,
    X,
    // The player: thirty seconds back and on, and the small window.
    FastForward, PictureInPicture2, Rewind,
    // Lane R2 (the household pages): sound, speakers, microphones, screens and home devices.
    AudioLines,
    Bluetooth,
    Blinds,
    Captions,
    Car,
    Cast,
    DoorOpen,
    Fan,
    House,
    LayoutGrid,
    Lightbulb,
    Mic,
    MicOff,
    Monitor,
    Pause,
    Pencil,
    Plug,
    Power,
    QrCode,
    Radio,
    SkipBack,
    SkipForward,
    Smartphone,
    Speaker,
    Square,
    Thermometer,
    Trash2,
    Tv,
    Undo2,
    Usb,
    UserPlus,
    Volume1,
    Volume2,
    VolumeX,
    Wand2,
    // W-0548: a call on a phone.
    Phone,
    PhoneOff,
    Video,
    VideoOff,
    // Polish lane two: marks the pages name that had no glyph and drew 'info'.
    Calendar,
    Circle,
    CircleDot,
    CircleCheck,
    CircleX,
    Contrast,
    Cpu,
    Database,
    Eye,
    GitBranch,
    HardDrive,
    Link as LinkGlyph,
    LockOpen,
    Maximize,
    MessageCircle,
    Tag,
    Wallet,
    Waves,
} from 'lucide-vue-next';

/* The 38-name vocabulary from mockups/assets/js/icons.js, mapped to lucide. */
const ICONS = {
    'home': Home,
    'search': Search,
    'bell': Bell,
    'check': Check,
    'x': X,
    'plus': Plus,
    'minus': Minus,
    'info': Info,
    'alert-triangle': TriangleAlert,
    'chevron-down': ChevronDown,
    'chevron-right': ChevronRight,
    'chevron-left': ChevronLeft,
    'arrow-right': ArrowRight,
    'arrow-up': ArrowUp,
    'arrow-down': ArrowDown,
    'external-link': ExternalLink,
    'menu': Menu,
    'grip-vertical': GripVertical,
    'globe': Globe,
    'lock': Lock,
    'clock': Clock,
    /* FE-B1 addition: BallotReceipt's "Copy receipt" button
       (PHASE_B_DESIGN_frontend.md §A.5 names icon=copy). */
    'copy': Copy,
    'map-pin': MapPin,
    'map': Map,
    'users': Users,
    'user': User,
    'file-text': FileText,
    'scale': Scale,
    'landmark': Landmark,
    'building': Building,
    'briefcase': Briefcase,
    'shield': Shield,
    'vote': Vote,
    'languages': Languages,
    'sliders': SlidersHorizontal,
    'book-open': BookOpen,
    'award': Award,
    'refresh-cw': RefreshCw, 'moon': Moon, 'battery': BatteryMedium, 'cable': EthernetPort, 'wifi': Wifi, 'offline': WifiOff,
    'bar-chart': ChartNoAxesColumnIncreasing,
    /* v2-shell additions (mockups/v3 icons.js vocabulary — Phase 1 port). */
    'message-square': MessageSquare,
    'graduation-cap': GraduationCap,
    'list-checks': ListChecks,
    'flag': Flag,
    'play': Play,
    /* Lane F1 (the one frame): the This box mark, the Accounts and keys button, the assistant, back and sign out. */
    'box': Server,
    'key': KeyRound,
    'sparkles': Sparkles,
    'arrow-left': ArrowLeft,
    'log-out': LogOut,
    /* Lanes R1 and R5 (the Me and box spaces): the marks of folders, music, pictures, films, the
       phone, mail and settings, so a page no longer borrows a nearby mark. */
    'folder': Folder,
    'music': Music,
    'image': ImageGlyph,
    'film': Film,
    'phone': Smartphone,
    'mail': Mail,
    'gear': Gear,
    /* Lane R2 (the household pages): the marks of sound, speakers, microphones, screens and home
       devices. They were the local household icon file; that file is gone. */
    'audio': AudioLines, 'bluetooth': Bluetooth, 'blinds': Blinds, 'captions': Captions, 'car': Car, 'cast': Cast,
    'door': DoorOpen, 'fan': Fan, 'house': House, 'layout': LayoutGrid, 'light': Lightbulb, 'lock-home': Lock,
    'mic': Mic, 'mic-off': MicOff, 'monitor': Monitor, 'pause': Pause, 'pencil': Pencil, 'plug': Plug,
    'power': Power, 'qr': QrCode, 'radio': Radio, 'previous': SkipBack, 'next': SkipForward,
    'speaker': Speaker, 'stop': Square, 'thermometer': Thermometer, 'trash': Trash2, 'tv': Tv, 'undo': Undo2, 'usb': Usb,
    'user-plus': UserPlus, 'volume-down': Volume1, 'volume-up': Volume2, 'mute': VolumeX, 'volume': Volume2, 'scene': Wand2,
    /* Polish lane two: names the pages already use, and the state marks of the shared components. */
    'unlock': LockOpen, 'fullscreen': Maximize, 'rewind': Rewind, 'fast-forward': FastForward, 'small-window': PictureInPicture2, 'check-circle': CircleCheck, 'x-circle': CircleX, 'circle': Circle, 'eye': Eye,
    'calendar': Calendar, 'link': LinkGlyph, 'wallet': Wallet, 'database': Database, 'hard-drive': HardDrive, 'cpu': Cpu,
    'call': Phone, 'hang-up': PhoneOff, 'video': Video, 'video-off': VideoOff,
    'record': CircleDot,
    'message-circle': MessageCircle, 'git-branch': GitBranch, 'contrast': Contrast, 'label': Tag, 'wave': Waves,
};

/* Icons whose geometry encodes reading direction — flipped under [dir="rtl"]
   via .icon--directional (frozen list from icons.js). */
const DIRECTIONAL = new Set([
    'chevron-right',
    'chevron-left',
    'arrow-right',
    'arrow-left',
    'external-link',
    'book-open',
]);

const props = defineProps({
    /** Kebab-case name from the icons.js vocabulary. Unknown → info. */
    name: { type: String, required: true },
    size: {
        type: String,
        default: 'base',
        validator: (v) => ['sm', 'base'].includes(v),
    },
    /** Accessible name. Set → role="img"; unset → decorative (aria-hidden). */
    label: { type: String, default: null },
});

const glyph = computed(() => {
    const found = ICONS[props.name];
    if (found) return found;
    if (import.meta.env?.DEV && !WARNED.has(props.name)) {
        WARNED.add(props.name);
        console.warn(`[Icon] unknown icon name "${props.name}"; it draws "info". Add it to Ui/Icon.vue or use a known name.`);
    }
    return Info;
});
const directional = computed(() => DIRECTIONAL.has(props.name));
</script>

<template>
    <component
        :is="glyph"
        class="icon"
        :class="{ 'icon--sm': size === 'sm', 'icon--directional': directional }"
        :role="label ? 'img' : undefined"
        :aria-label="label || undefined"
        :aria-hidden="label ? undefined : 'true'"
    />
</template>
