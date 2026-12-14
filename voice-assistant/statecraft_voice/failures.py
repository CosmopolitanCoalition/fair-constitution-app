"""Every failure of the room voice loop in one plain sentence that says what to do.

The node holds the same sentences in app/Services/Assistant/Voice/VoiceFailures.php. A test on the
node checks that both copies match, so the room and the screen always say the same words."""
import socket
import urllib.error

SENTENCES = {
    "no_mic": "No microphone is working, so check that it is plugged in and switched on.",
    "stt_down": "Speech to text is not running, so restart the voice service on this box.",
    "tts_down": "Speech output is not running, so restart the voice service on this box.",
    "node_down": "I cannot reach the node, so check that it is switched on and on the network.",
    "model_down": "The assistant model did not answer, so try again in a minute or check Connected services.",
    "tool_refused": "I may not use that tool for you, so check the tool switches under My node, Assistant.",
    "no_permission": "You have not given me the right for that, so change it under Datastores and permissions.",
    "key_refused": "This speaker is not allowed to answer, so pair it again under Settings, Apps and devices.",
    "server_error": "The node had a problem with that request, so try again in a minute.",
}


def sentence(code):
    return SENTENCES.get(code, SENTENCES["server_error"])


def for_http(status):
    """The failure code of an HTTP answer from the node that is not a success."""
    return "key_refused" if status in (401, 403) else "server_error"


def for_exception(e):
    """The failure code of a call to the node that got no answer."""
    if isinstance(e, urllib.error.HTTPError):
        return for_http(e.code)
    if isinstance(e, (urllib.error.URLError, socket.timeout, TimeoutError, ConnectionError, OSError)):
        return "node_down"
    return "server_error"
