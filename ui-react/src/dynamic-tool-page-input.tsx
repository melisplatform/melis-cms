import { useEffect, useState } from 'react'
import { PagePicker } from './PagePicker'
import { fetchPageTitle } from './cms-tree-api'
import { peLang } from './page-editor-i18n'

/**
 * "MelisCms page", an input type of the dynamic tools (melis-dynamic-tool, Mantis 0011724): the
 * field holds the id of a page, picked in the site tree. Registered in the list of input types of
 * melis-dynamic-tool (window.__MelisDynamicToolInputs, see its ui-react/src/inputs.tsx); its PHP
 * half is src/DynamicTool/PageInputType.php. Its own setting: root = the page whose branch is
 * offered (none = every site).
 */

const TEXTS = {
  en: { pick: 'Choose a page', root: 'Start from the page', rootHint: 'Only the pages under it can be picked. None: every site.', everySite: 'Every site', clear: 'Clear', picture: 'Page of the site tree' },
  fr: { pick: 'Choisir une page', root: 'À partir de la page', rootHint: 'Seules les pages sous elle peuvent être choisies. Aucune : tous les sites.', everySite: 'Tous les sites', clear: 'Effacer', picture: "Page de l'arbre du site" },
}
const tx = () => TEXTS[peLang()]

/** Props as melis-dynamic-tool gives them (InputProps / InputSettingsProps of its inputs.tsx). */
interface Field { name: string; params?: Record<string, unknown> }
interface InputProps { field: Field; value: string; disabled: boolean; id: string; onChange: (text: string) => void }
interface SettingsProps { params: Record<string, unknown>; onChange: (params: Record<string, unknown>) => void }

const rootOf = (params: Record<string, unknown> | undefined) => Number(params?.root) || undefined

/** The name of a page, read once it is known (the id until then). */
function usePageTitle(id: number) {
  const [title, setTitle] = useState('')
  useEffect(() => {
    let live = true
    setTitle('')
    if (id) fetchPageTitle(id).then((text) => { if (live) setTitle(text) }).catch(() => {})
    return () => { live = false }
  }, [id])
  return title
}

/** In the form of a record: the page picker (the tree, from the root page of the field when it has one). */
function PageInput({ field, value, disabled, id, onChange }: InputProps) {
  const page = Number(value) || 0
  const title = usePageTitle(page)
  if (disabled) {
    return <span id={id} data-testid="dynamic-tool-record-input" data-field={field.name} data-input="page" style={{ fontSize: 14 }}>{page ? `${title || '…'} (#${page})` : '—'}</span>
  }
  return (
    <div id={id} data-testid="dynamic-tool-record-input" data-field={field.name} data-input="page" data-value={value} style={{ display: 'flex', gap: 6, alignItems: 'flex-start' }}>
      <div style={{ flex: 1, minWidth: 0 }}>
        {/* inline: the tree opens in the flow of the form (a floating panel is cut by the record window) */}
        <PagePicker value={page} root={rootOf(field.params)} placeholder={tx().pick} inline onChange={(picked) => onChange(String(picked))} />
      </div>
      {page > 0 && (
        <button type="button" title={tx().clear} aria-label={tx().clear} data-testid="dynamic-tool-page-clear" onClick={() => onChange('')}
          style={{ width: 36, height: 36, borderRadius: 8, border: '1px solid var(--color-border,#e5e7eb)', background: 'var(--color-background,#fff)', cursor: 'pointer' }}>×</button>
      )}
    </div>
  )
}

/** Its setting in the Form fields card of the configurator: the page whose branch is offered. */
function PageSettings({ params, onChange }: SettingsProps) {
  const root = rootOf(params) ?? 0
  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: 6 }} data-testid="dynamic-tool-page-settings">
      <span style={{ fontSize: 13, fontWeight: 600 }} title={tx().rootHint}>{tx().root}</span>
      <div style={{ display: 'flex', gap: 6, alignItems: 'center' }}>
        <div style={{ flex: 1, minWidth: 0 }}><PagePicker value={root} placeholder={tx().everySite} inline onChange={(picked) => onChange({ root: picked })} /></div>
        {root > 0 && <button type="button" title={tx().clear} aria-label={tx().clear} onClick={() => onChange({})}
          style={{ width: 36, height: 36, borderRadius: 8, border: '1px solid var(--color-border,#e5e7eb)', background: 'var(--color-background,#fff)', cursor: 'pointer' }}>×</button>}
      </div>
      <span style={{ fontSize: 12, color: 'var(--color-muted-foreground)' }}>{tx().rootHint}</span>
    </div>
  )
}

declare global {
  interface Window {
    __MelisDynamicToolInputs?: unknown[]
  }
}

;(window.__MelisDynamicToolInputs ||= []).push({
  type: 'page',
  Input: PageInput,
  // In View: the id (the name is shown by the input itself; read gives a text at once).
  read: (_field: Field, value: string) => (value ? `#${value}` : ''),
  Preview: () => (
    <span data-testid="dynamic-tool-page-preview" style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', height: 36, padding: '0 10px', borderRadius: 8, border: '1px solid var(--color-border,#e5e7eb)', fontSize: 13, color: 'var(--color-muted-foreground)' }}>
      {tx().picture}<span>▾</span>
    </span>
  ),
  Settings: PageSettings,
  summary: (params: Record<string, unknown>) => (rootOf(params) ? `${tx().root} #${rootOf(params)}` : tx().everySite),
})
