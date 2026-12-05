import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
export declare function chatPreferenceItems(): ItemList<Mithril.Children>;
/**
 * Pendura a seção na `SettingsPage`. Por nome de módulo, como o NotificationGrid
 * em index.tsx: a página fica num chunk lazy do core.
 */
export declare function bindSettingsPage(): void;
