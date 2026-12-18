/* Lane wi-voice-state-card - the state of the room voice loop of this screen, shared by the overlay
   (which reads it from the node) and the assistant drawer (which shows the same word). Null when the
   loop is quiet or this screen has no overlay. */
import { ref } from 'vue';

export const roomLoopState = ref(null);
