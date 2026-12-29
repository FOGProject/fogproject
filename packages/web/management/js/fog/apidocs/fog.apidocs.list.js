/**
 * Renders this server's OpenAPI document in the API Documentation page.
 *
 * Waits for SwaggerUIBundle rather than assuming it is already there, and the
 * reason is FOG's own navigation. Clicking the menu item does not reload the
 * page: fog.common.js reads X-FOG-JavaScripts off the response and appends the
 * scripts for the new node. On that path document.readyState is already
 * 'complete', so a DOMContentLoaded handler never fires and the naive fallback
 * -- run immediately instead -- runs before the sibling script has finished
 * executing. swagger-ui-bundle.js is 1.5MB, so it loses that race every time,
 * and the page then reported a missing file when the file was there all along.
 *
 * The definitions, the addresses and the texts come from attributes escaped
 * by the page.
 *
 * Deliberately does not pre-fill the signed-in user's API token. It would
 * save a paste, at the cost of writing a live credential into the page for
 * anything with DOM access to read. Use Authorize instead.
 */
/* global SwaggerUIBundle, SwaggerUIStandalonePreset, FogRequestSnippets */
(function () {
    'use strict';

    // 1.5MB over a slow link takes a moment; 20s is generous without spinning
    // forever when the asset really is absent.
    var POLL_MS = 100;
    var MAX_TRIES = 200;

    function report(container, canonicalUrl, waitedMs) {
        // Name which of the two things went wrong rather than always blaming
        // the file, which sent someone looking for an asset that was present.
        var heading = document.createElement('div');
        heading.className = 'alert alert-warning';
        heading.textContent = 'The API reference could not be displayed.';
        container.appendChild(heading);

        var detail = document.createElement('p');
        detail.textContent = 'Working out why...';
        container.appendChild(detail);

        var link = document.createElement('p');
        var anchor = document.createElement('a');
        anchor.href = canonicalUrl;
        anchor.target = '_blank';
        anchor.rel = 'noopener';
        anchor.textContent = 'The raw OpenAPI document is still available here.';
        link.appendChild(anchor);
        container.appendChild(link);

        var asset = typeof SwaggerUIBundle === 'undefined'
            ? 'swagger-ui-bundle.js'
            : 'swagger-ui-standalone-preset.js';
        var bundleUrl = '../management/js/' + asset;
        window.fetch(bundleUrl, { method: 'HEAD', credentials: 'same-origin' })
            .then(function (response) {
                if (response.ok) {
                    detail.textContent = asset + ' is present but had not finished '
                        + 'loading after ' + Math.round(waitedMs / 1000) + ' seconds. Reload the '
                        + 'page; if it keeps happening, check the browser console for a script '
                        + 'error.';
                } else {
                    detail.textContent = asset + ' is missing from the web root '
                        + '(HTTP ' + response.status + '). Re-run the installer so the '
                        + 'management assets are copied into place.';
                }
            })
            .catch(function () {
                detail.textContent = asset + ' could not be fetched at all. Check '
                    + 'that the web server serves management/js/, then reload.';
            });
    }

    /**
     * The snippet panel under an executed request.
     *
     * Off by default, and worth turning on here because the reference is the
     * page an admin lands on to work out how to drive this server from
     * somewhere else -- the answer being one tab away from the request they
     * just ran beats reconstructing it from the operation blocks.
     *
     * fog.apidocs.snippets.js supplies the generators and the config together,
     * because the two have to agree: a generator named in the config with no
     * function behind it is dropped silently. If the file did not load,
     * render() uses noCommand instead.
     */
    function snippetOptions() {
        if (typeof FogRequestSnippets === 'undefined') {
            return {};
        }
        return {
            requestSnippetsEnabled: true,
            requestSnippets: FogRequestSnippets.config()
        };
    }

    /**
     * The plugin for a page without fog.apidocs.snippets.js. It draws no
     * command: Swagger UI's own curl panel shows the token (#4333).
     */
    var noCommand = {
        wrapComponents: {
            curl: function () {
                return function () {
                    return null;
                };
            }
        }
    };

    /**
     * Joins a line such as "9457) that also keeps" to the text line before it.
     *
     * Swagger UI's Markdown makes a numbered list of it. CommonMark does not:
     * only a list that starts at 1 can follow a line of text directly. A line
     * inside a list, a code block, a quote, a table or an HTML block stays.
     */
    function joinWrappedNumbers(source) {
        var NUMBER = /^ {0,3}(\d{1,9})[.)](?:\s|$)/m;
        if (typeof source !== 'string' || !NUMBER.test(source)) {
            return source;
        }
        var out = [];
        var fence = '';
        // What the line before is: 'text' in a paragraph of its own, 'other'
        // inside a list, a quote or such, or '' when no block is open.
        var before = '';
        // The indent of the content of the outermost open list, or -1.
        var list = -1;
        source.split(/\r?\n/).forEach(function (line) {
            var indent = line.search(/\S/);
            var mark = /^\s*(`{3,}(?=[^`]*$)|~{3,})(.*)$/.exec(line);
            var item = /^(\s*(?:[-+*]|\d{1,9}[.)]))(\s+|$)/.exec(line);
            var number = NUMBER.exec(line);
            if (fence) {
                if (mark && mark[1][0] === fence[0] && mark[1].length >= fence.length && !mark[2].trim()) {
                    fence = '';
                }
            } else if (indent < 0) {
                before = '';
            } else if (mark) {
                fence = mark[1];
                before = '';
            } else if (before === 'text' && number && parseInt(number[1], 10) !== 1) {
                out[out.length - 1] = out[out.length - 1].replace(/\s+$/, '') + ' ' + line.trim();
                return;
            } else if (/^ {0,3}(?:#{1,6}(?:\s|$)|=+\s*$|([-*_])(?:\s*\1){2,}\s*$)/.test(line)) {
                // A heading or a rule ends what is before it.
                before = '';
                list = -1;
            } else if (item && (indent < 4 || list >= 0)) {
                var content = item[1].length + (item[2].length || 1);
                list = list < 0 || indent < list ? content : list;
                before = 'other';
            } else if (!before) {
                // The first line of a block.
                if (indent < list) {
                    list = -1;
                }
                before = list >= 0 || indent > 3 || /^[>|<]/.test(line.trim()) ? 'other' : 'text';
            }
            out.push(line);
        });
        return out.join('\n');
    }

    /**
     * What the page adds to Swagger UI: the title of a document, with all the
     * rest of its introduction in one closed section, and the Markdown fix.
     *
     * Whether the section is open is kept on the mount. Swagger UI draws the
     * introduction again for each version, and the mount outlives a visit.
     */
    function fogIntroduction(texts, urls, mount) {
        return function (system) {
            var h = system.React.createElement;

            function CopyButton() {
                var state = system.React.useState('');
                var address = system.React.useRef(null);
                function done(copied) {
                    state[1](copied ? texts.copied : texts.copyFailed);
                }
                function copy() {
                    if (navigator.clipboard && window.isSecureContext) {
                        navigator.clipboard.writeText(urls.v2).then(
                            function () { done(true); },
                            function () { done(false); }
                        );
                        return;
                    }
                    // A page over HTTP has no Clipboard API.
                    var selection = window.getSelection();
                    selection.selectAllChildren(address.current);
                    var copied = false;
                    try {
                        copied = document.execCommand('copy');
                    } catch (e) {
                        copied = false;
                    }
                    done(copied);
                }
                return h('span', null,
                    h('code', {ref: address}, urls.v2),
                    ' ',
                    h('button', {
                        type: 'button',
                        className: 'btn btn-sm btn-secondary',
                        onClick: copy
                    }, texts.copy),
                    ' ',
                    h('span', {role: 'status'}, state[0])
                );
            }

            function Documents() {
                return h('div', {className: 'fog-apidocs-documents'},
                    h('p', null, texts.documents),
                    h('ul', null,
                        h('li', null, texts.v1, ' ',
                            h('a', {href: urls.v1, target: '_blank', rel: 'noopener'}, urls.v1)),
                        h('li', null, texts.v2, ' ', h(CopyButton), ' ', texts.needsToken)
                    )
                );
            }

            return {
                wrapComponents: {
                    InfoContainer: function (Original) {
                        return function (props) {
                            var info = props.specSelectors.info();
                            if (!info || !info.get('title')) {
                                return h(Original, props);
                            }
                            return h('div', {className: 'fog-apidocs-info'},
                                h('div', {className: 'info'},
                                    h('h1', {className: 'title'},
                                        info.get('title'),
                                        h('span', null,
                                            h(props.getComponent('VersionStamp'), {version: info.get('version')}),
                                            // The component of the document's own version fills this in.
                                            h(props.getComponent('OpenAPIVersion'), {oasVersion: '2.0'})
                                        )
                                    )
                                ),
                                h('details', {
                                    className: 'fog-apidocs-about',
                                    open: !!mount.fogAboutOpen,
                                    onToggle: function (event) {
                                        mount.fogAboutOpen = event.currentTarget.open;
                                    }
                                },
                                h('summary', null, texts.about),
                                h(Original, props),
                                h(props.getComponent('Markdown', true), {source: texts.tokens}),
                                h(Documents))
                            );
                        };
                    },
                    Markdown: function (Original) {
                        return function (props) {
                            return h(Original, Object.assign({}, props, {
                                source: joinWrappedNumbers(props.source)
                            }));
                        };
                    }
                }
            };
        };
    }

    function fogStandalonePreset(label, mount) {
        function empty() {
            return null;
        }
        return SwaggerUIStandalonePreset.map(function (plugin) {
            return function (system) {
                var definition = plugin(system);
                var Topbar = definition.components && definition.components.Topbar;
                if (!Topbar) {
                    return definition;
                }
                // Adapt the native component before the preset wraps it
                // in its error boundary.
                definition.components = Object.assign({}, definition.components, {
                    Logo: empty,
                    DarkModeToggle: empty,
                    Topbar: class extends Topbar {
                        constructor(props, context) {
                            super(props, context);
                            // FOG owns the navigation URL and its history state.
                            this.setSearch = function () {};
                        }
                        componentDidMount() {
                            super.componentDidMount();
                            // The label has no setting. React writes this text
                            // only once, because it never changes.
                            mount.querySelector('.topbar .select-label span').textContent = label;
                        }
                    }
                });
                return definition;
            };
        });
    }

    function render(container, mount) {
        var definitions = JSON.parse(container.getAttribute('data-definitions'));
        var texts = JSON.parse(container.getAttribute('data-texts'));
        var urls = {
            v1: container.getAttribute('data-v1-url'),
            v2: container.getAttribute('data-v2-url')
        };
        var snippets = snippetOptions();
        // The introduction comes last, so it is around the component of each
        // OpenAPI version.
        var plugins = [
            snippets.requestSnippetsEnabled ? FogRequestSnippets.plugin : noCommand,
            fogIntroduction(texts, urls, mount)
        ];
        SwaggerUIBundle(Object.assign({
            urls: definitions,
            'urls.primaryName': definitions[0].name,
            // domNode rather than dom_id, because the node this renders into
            // is one we own and keep (see boot()), not the server-rendered
            // container, which is thrown away on every page navigation.
            domNode: mount,
            deepLinking: true,
            presets: [SwaggerUIBundle.presets.apis, fogStandalonePreset(texts.label, mount)],
            plugins: plugins,
            // With urls set, the native Topbar renders a definition selector.
            layout: 'StandaloneLayout',
            validatorUrl: null,
            // 'none', not 'list'. 'list' expands every tag group on load, and
            // this document is generated: 69 tags x the ten generic routes each
            // class gets (list, create, get, update, delete, search, count,
            // names, ids, join) is 716 operations, which Swagger UI renders as
            // 17,400 DOM nodes before the page is usable. 'none' renders the 69
            // tag headers only -- 1,672 nodes -- and expands on demand. Measured
            // on the 1.6 lab: settled render 4.3s -> 2.5s, and every subsequent
            // interaction stops reconciling a 17k-node tree.
            //
            // A hand-written spec would never hit this; one generated from the
            // class list grows an operation block every time a class or a plugin
            // is added, so the default that suits a 20-operation API is the wrong
            // one here by construction.
            docExpansion: 'none',
            // Collapsed groups need a way in other than scrolling 69 headers.
            filter: true,
            // Depth 1 still walks all 70 schemas at startup. The models section
            // is reference material read on purpose, not on arrival.
            defaultModelsExpandDepth: 0,
            // Same-origin, so the browser sends the session cookie and try-it
            // works against this very server.
            withCredentials: true
        }, snippets));
    }

    function boot() {
        var container = document.getElementById('apidocs-container');
        if (!container) {
            return;
        }
        var definitionConfig = container.getAttribute('data-definitions');
        if (!definitionConfig) {
            return;
        }
        // A full page load fires DOMContentLoaded and an AJAX navigation calls
        // boot() directly, so guard against rendering twice into one container.
        if (container.getAttribute('data-apidocs-booted') === '1') {
            return;
        }
        container.setAttribute('data-apidocs-booted', '1');

        /**
         * Reuse the console this session already built, rather than building
         * a second one.
         *
         * Every visit to this page used to construct a fresh SwaggerUIBundle,
         * and the previous one was never taken down: FOG's AJAX navigation
         * replaces the page with ajaxPageWrapper.empty().html(data), which
         * tears the DOM out from under React without unmounting it, and the
         * bundle exposes no unmount API to call even if there were somewhere
         * to call it from. Measured on the 1.6 lab with forced GC, bouncing
         * between the dashboard and this page: 10MB, 32, 52, 70, 90 -- a flat
         * ~20MB per visit that collection never reclaimed.
         *
         * The retainer lives inside the bundle and is tied to deepLinking
         * (with it off, an instance is fully collectable; with it on, ~5MB
         * survives per instance, and more once the re-executed bundle is held
         * alive too). Rather than hunt a reference we cannot reach from here,
         * this stops creating the second instance at all: the rendered node is
         * kept and moved into each new container. One instance per session, so
         * nothing accumulates, and coming back to the page is now a DOM move
         * rather than a full re-render.
         *
         * Kept on window deliberately, not in this closure. renderPage() in
         * fog.common.js re-adds every node script on each navigation, so this
         * file is re-executed each visit and a closure variable would be a
         * fresh, empty one every time.
         */
        var cached = window.fogApidocsConsole;
        if (cached && cached.getAttribute('data-definitions') === definitionConfig) {
            // The introduction is closed at each new visit.
            cached.fogAboutOpen = false;
            var about = cached.querySelector('.fog-apidocs-about');
            if (about) {
                about.open = false;
            }
            container.appendChild(cached);
            return;
        }

        // Our own node inside the server-rendered container. The container is
        // replaced on every navigation; this is what survives.
        var mount = document.createElement('div');
        mount.setAttribute('data-definitions', definitionConfig);
        container.appendChild(mount);

        var tries = 0;
        (function waitForBundle() {
            if (!container.isConnected) {
                return;
            }
            if (typeof SwaggerUIBundle !== 'undefined' && typeof SwaggerUIStandalonePreset !== 'undefined') {
                render(container, mount);
                // Only cache once it has actually rendered, so a failed load
                // is retried on the next visit instead of being remembered.
                window.fogApidocsConsole = mount;
                return;
            }
            tries += 1;
            if (tries >= MAX_TRIES) {
                report(container, container.getAttribute('data-v1-url'), POLL_MS * tries);
                return;
            }
            window.setTimeout(waitForBundle, POLL_MS);
        }());
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
}());
