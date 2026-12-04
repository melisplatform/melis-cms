import CmsPage from './CmsPage'
import CmsSidebar from './CmsSidebar'
import SiteRedirectPage from './SiteRedirectPage'
import TemplatePage from './TemplatePage'
import CmsLanguagePage from './CmsLanguagePage'
import CmsPlatformIdPage from './CmsPlatformIdPage'
import CmsStylePage from './CmsStylePage'
import SitesPage from './SitesPage'
import MiniTemplatePage from './MiniTemplatePage'
import MenuManagerPage from './MenuManagerPage'
// "MelisCms page", an input type of the dynamic tools (registers itself; melis-dynamic-tool, Mantis 0011724)
import './dynamic-tool-page-input'

/**
 * Brick entry point. MelisCms ships SEVERAL React tools from this single bundle; each
 * self-registers under its own id and the host discovery lists them from the multi-brick
 * manifest (public/ui-react/brick.manifest.json → `bricks: [...]`).
 *  - cms           → page tree (Sidebar) + page editor content area (/melis-cms/page),
 *  - cms-site-301  → 301 redirects, native full-React list+form (/melis-cms/site-301),
 *  - cms-templates → templates, native React list (create/edit = legacy iframe) (/melis-cms/templates).
 */
declare global {
  interface Window {
    __melisRegisterBrick?: (b: { id: string; Component?: unknown; Sidebar?: unknown }) => void
  }
}

window.__melisRegisterBrick?.({ id: 'cms', Component: CmsPage, Sidebar: CmsSidebar })
window.__melisRegisterBrick?.({ id: 'cms-site-301', Component: SiteRedirectPage })
window.__melisRegisterBrick?.({ id: 'cms-templates', Component: TemplatePage })
window.__melisRegisterBrick?.({ id: 'cms-languages', Component: CmsLanguagePage })
window.__melisRegisterBrick?.({ id: 'cms-platform-ids', Component: CmsPlatformIdPage })
window.__melisRegisterBrick?.({ id: 'cms-styles', Component: CmsStylePage })
window.__melisRegisterBrick?.({ id: 'cms-sites', Component: SitesPage })
window.__melisRegisterBrick?.({ id: 'cms-mini-templates', Component: MiniTemplatePage })
window.__melisRegisterBrick?.({ id: 'cms-menu-manager', Component: MenuManagerPage })
