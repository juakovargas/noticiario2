const names: Record<string, string> = {
    x: 'X (Twitter)',
    tiktok: 'TikTok',
    youtube: 'YouTube',
    instagram: 'Instagram',
    facebook: 'Facebook',
};

export function platformName(platform: string, t: (key: string) => string): string {
    return names[platform] ?? t('channels.platform.other');
}
