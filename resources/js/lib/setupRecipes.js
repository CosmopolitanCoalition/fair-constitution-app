/* Guided setup for a connected service, one entry per service. A new service gets a wizard by adding its
 * steps here and its words to c_personal.json (rc_<id>_<key>_t and _b).
 * kind: read (the person does it elsewhere and ticks it) | secret | connect | pick | try */
export const RECIPES = {
    home_assistant: [
        { key: 'have', kind: 'read', link: 'https://www.home-assistant.io/installation/' },
        { key: 'devices', kind: 'read', link: 'https://www.home-assistant.io/integrations/webostv/' },
        { key: 'token', kind: 'read' },
        { key: 'vault', kind: 'secret' },
        { key: 'connect', kind: 'connect' },
        { key: 'tv', kind: 'pick' },
        { key: 'try', kind: 'try' },
    ],
    zabbix: [
        { key: 'have', kind: 'read', link: 'https://www.zabbix.com/download' },
        { key: 'token', kind: 'read', link: 'https://www.zabbix.com/documentation/current/en/manual/web_interface/frontend_sections/users/api_tokens' },
        { key: 'vault', kind: 'secret' },
        { key: 'connect', kind: 'connect' },
        { key: 'try', kind: 'try' },
    ],
    cloudflare: [
        { key: 'have', kind: 'read', link: 'https://developers.cloudflare.com/fundamentals/manage-domains/add-site/' },
        { key: 'token', kind: 'read', link: 'https://developers.cloudflare.com/fundamentals/api/get-started/create-token/' },
        { key: 'vault', kind: 'secret' },
        { key: 'connect', kind: 'connect' },
        { key: 'tunnel', kind: 'read', link: 'https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/' },
    ],
};
