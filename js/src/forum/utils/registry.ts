/**
 * Lê um módulo de outra extensão no registro de exports do Flarum, sem importá-lo.
 * Um `import` estático tornaria a extensão obrigatória e quebraria o boot do chat
 * sem ela; por aqui o recurso só não aparece.
 *
 * `checkModule`, não `get`: `get` loga "No module found" a cada falha e lança com
 * `flarum.debug` ligado. Só enxerga módulos já carregados; para estender um
 * componente que pode ser lazy, use `extend('ext:vendor/ext/caminho', ...)`.
 *
 * @returns o módulo como registrado, ou null se a extensão não está ativa.
 */
export function registryModule(extension: string, path: string): any {
  const registry = (window as any)?.flarum?.reg;

  if (!registry) return null;

  try {
    const found = typeof registry.checkModule === 'function' ? registry.checkModule(extension, path) : registry.get?.(extension, path);

    return found || null;
  } catch {
    return null;
  }
}

/** O export padrão do módulo (um componente, em geral), ou null. */
export function registryDefault(extension: string, path: string): any {
  const found = registryModule(extension, path);

  return found ? (found.default ?? found) : null;
}
