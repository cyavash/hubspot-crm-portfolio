# Functionly focused templates

[Live preview](https://cyavash.github.io/hubspot-crm-portfolio/functionly.html)

![Rendered preview](../../functionly-preview.webp)

Newly authored focused HubL templates based on the original client website's information architecture and identity, using existing brand artwork. These files are a separate, focused package rather than a complete original theme export.

## Homepage

[Homepage template](templates/home.html) · [Modules](modules) · [Blog preview](https://cyavash.github.io/hubspot-crm-portfolio/functionly-blog.html)

The homepage adapts the public Functionly page layout and product media. The original [earlier theme](https://github.com/cyavash/Functionly) remains separate. This is a portfolio implementation, with links to Functionly for signup and login. Video, customer logos and feature illustrations use public Functionly URLs. The cover, video fallback and brand mark are local.

Run `python3 themes/functionly/build.py` from the repository root to regenerate `functionly.html` for GitHub Pages. This renders the field defaults, shared styles and scripts used here. Only the small subset of HubL used by this homepage is supported. Both versions link to the live Functionly site. Newsletter enrollment takes place there.

## Scope and validation

The native HubSpot blog listing uses `contents`, post URLs, featured images, author metadata and server-generated previous/next page links. JavaScript search filters the current loaded page and identifies that scope in its label. The article template renders HubSpot's CMS-authored post body, title, author and publish date. The static preview provides a three-card editorial layout and an independently written sample article with a contents rail. Its category chips demonstrate filtering over the loaded cards; public client article links open their original destinations.

The HubL article is intentionally minimal: the CMS rich-text body supplies article sections; the preview's fixed contents rail is not injected into arbitrary portal articles.

Upload the whole directory as a theme to a HubSpot test portal, configure page metadata and navigation routes, and preview the relevant template. Static desktop/mobile accessibility and interaction checks do not constitute HubL compilation or portal editor validation. Those portal checks remain outstanding.
