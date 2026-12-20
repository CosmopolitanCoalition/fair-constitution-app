/* Lane V1 (W-0973): what a page adds to its voice contract (lib/pageVoice.js).

   Every page in the shell already has a contract derived from its own controls. A page calls
   this only where that is not enough:

     usePageVoice({ sealed: true })                       the page shows a ballot: no text and no
                                                          choice of it is reported or read aloud
     usePageVoice({ controls: () => [{ name, run }] })    a command no control of the page holds

   A declared entry is pressed, never set, and never holds a value. The declaration lives for the
   time the page is mounted. */
import { onBeforeUnmount, onMounted } from 'vue';
import { declarePageVoice } from '@/lib/pageVoice.js';

export function usePageVoice(spec) {
    let undo = null;
    onMounted(() => { undo = declarePageVoice(spec); });
    onBeforeUnmount(() => { undo?.(); undo = null; });
}
