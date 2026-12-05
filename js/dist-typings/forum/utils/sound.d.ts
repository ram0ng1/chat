/**
 * Som de notificação. Não toca se o canal da mensagem está na tela e em foco, e é
 * limitado por tempo para uma rajada de mensagens soar uma vez só. O admin escolhe
 * o arquivo; a preferência do usuário de silenciar vence.
 */
/** Valor de `ramon-chat.sound` que silencia; o padrão 'default' segue o fórum. */
export declare const SOUND_OFF = "off";
/** Se o usuário silenciou o som. Aceita um `false` gravado por versões antigas. */
export declare function soundMuted(): boolean;
export declare function playNotificationSound(): void;
/** Toca uma vez ignorando o limite e a preferência; para a prévia do admin. */
export declare function previewSound(name: string): void;
