/**
 * Opções de tamanho de mensagem e os limites que a API aplica a um valor próprio.
 * Sincronizado à mão com `maxMessageLength` do ChannelResource; o servidor limita
 * de qualquer forma.
 */
export declare const LENGTH_STEPS: number[];
export declare const MIN_LENGTH = 100;
export declare const MAX_LENGTH = 50000;
/** Se o valor salvo é uma das opções prontas. Fora delas, o form abre no campo próprio. */
export declare function isPresetLength(chars: number): boolean;
/**
 * Valor próprio como será gravado: limitado ao intervalo da API, ou null se vazio
 * ou inválido (null segue o padrão do fórum).
 */
export declare function clampMessageLength(raw: string): number | null;
