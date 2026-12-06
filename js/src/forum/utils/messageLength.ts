/**
 * Opções de tamanho de mensagem e os limites que a API aplica a um valor próprio.
 * Sincronizado à mão com `maxMessageLength` do ChannelResource; o servidor limita
 * de qualquer forma.
 */
export const LENGTH_STEPS = [500, 1000, 2000, 3000, 4000, 8000, 16000];
export const MIN_LENGTH = 100;
export const MAX_LENGTH = 50000;

/** Se o valor salvo é uma das opções prontas. Fora delas, o form abre no campo próprio. */
export function isPresetLength(chars: number): boolean {
  return LENGTH_STEPS.includes(chars);
}

/**
 * Valor próprio como será gravado: limitado ao intervalo da API, ou null se vazio
 * ou inválido (null segue o padrão do fórum).
 */
export function clampMessageLength(raw: string): number | null {
  const chars = Number(raw.trim());

  if (raw.trim() === '' || !Number.isFinite(chars) || chars <= 0) return null;

  return Math.max(MIN_LENGTH, Math.min(MAX_LENGTH, Math.round(chars)));
}
