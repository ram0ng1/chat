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
export declare function registryModule(extension: string, path: string): any;
/** O export padrão do módulo (um componente, em geral), ou null. */
export declare function registryDefault(extension: string, path: string): any;
