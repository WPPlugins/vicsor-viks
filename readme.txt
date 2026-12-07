=== Vicsor Viks — AI Site Guide ===
Contributors: vicsor
Tags: ai chat, ai assistant, virtual assistant, site search, claude
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.4.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI chatbot guide for your site: an animated fox answers visitors from your own pages, points at the right place and leads them to you.

== Description ==

Viks is a small animated fox that lives on top of your pages. Instead of a chat box in the corner he:

* **walks** across the page and **points with his paw** at the button, price or section the visitor needs;
* **sees** the page: what is on screen, which section the visitor is reading and which pages they visited;
* **answers** questions with AI (through the WordPress AI Client, or ChatGPT / Claude with your own API key) using only your pages and the facts you give him;
* **suggests** other pages of the site as one-tap links;
* **hands over to you**: when a visitor wants to order, book or talk to a person, he shows your contact buttons (phone, e-mail, messenger, contact page).

It suits any site: services, studios, brands, portfolios, small businesses. WooCommerce is not needed.

= Features =

* Animated guide with frame animation, a chat bubble that stays out of the way and a bottom sheet on phones.
* AI chat through the WordPress AI Client (WordPress 7.0+): the provider and its key are set once for the whole site in Settings → Connectors. Or ChatGPT (OpenAI) / Claude (Anthropic) on your own key, with a choice of models and an estimate of the cost per 1,000 answers.
* Knowledge base: Viks reads every page of your site once, again a minute after you update a page, and every night at 03:00 only the pages that changed (deleted pages leave the base). For each page he keeps a short summary, key facts and prices. WP-CLI: `wp viks-ai-manager kb`.
* Translation-ready: every admin and visitor text can be translated.
* Offline mode: without AI (or above your daily limit) Viks still greets, walks, points at elements and finds pages by keywords.
* Scenarios: greet after N seconds, point at the main button of the page, help a visitor who is idle, scrolled far or about to leave. A visual editor, no code.
* Contact buttons: phone, e-mail, messenger link and the contact page.
* Conversation log: read what visitors asked, on which page and at which scroll position (can be turned off).
* Limits that protect your AI bill: messages per visitor (renewing every N days), per hour, and AI answers per day for the whole site.
* Test mode: only administrators see the guide until you are happy with it.
* Multilingual sites with Polylang: the page language is detected, the AI answers in it, the site map uses that language's pages and menus.
* Lightweight and safe: no jQuery, loads after the page is idle, all markup lives in a Shadow DOM so your theme is never affected. Respects "reduce motion", works with the keyboard.

= For developers =

Viks has hooks for add-ons and themes: the prompt sections (`viks_am_prompt_sections`), the reply fields (`viks_am_reply_fields`), the request and the answer (`viks_am_request`, `viks_am_response`, `viks_am_finished`), admin pages and cards (`viks_am_admin_tabs`, `viks_am_admin_tab_{tab}`), the knowledge base (`viks_am_kb_indexed`, `viks_am_kb_sources`), the front config (`viks_am_front_config`, `viks_am_enqueued`) and front-end hooks in `window.ViksAI.hooks`. A small public API: `ViksAI.say( 'Hello!' )`, `ViksAI.point( '.price', 'Here are the prices' )`, `ViksAI.home()`.

== Installation ==

1. Install and activate the plugin.
2. Connect the AI. On WordPress 7.0+ connect a provider in **Settings → Connectors**: Viks uses it automatically. Or open **Viks AI → AI & knowledge**, choose ChatGPT (OpenAI) or Claude (Anthropic) and paste your API key (platform.openai.com → API keys, or platform.claude.com → API keys). Press **Test connection**.
3. Write a few facts about your business and press **Rebuild the knowledge base**.
4. Add your contacts on **Limits & privacy** and copy the privacy paragraph into your privacy policy.
5. Turn off **Test mode** on the Overview when you are happy with the guide.

== Frequently Asked Questions ==

= Do I need an account with an AI provider? =

For AI answers, yes. On WordPress 7.0+ Viks uses the provider you connected for the whole site in Settings → Connectors. If you prefer, or on an older WordPress, use your own API key of ChatGPT (OpenAI) or Claude (Anthropic). You pay the provider directly for what is used and can switch at any time. Without AI he works in offline mode (greets, points, finds pages by keywords).

= How much does it cost? =

The plugin is free. The AI costs depend on the model; with your own key the admin shows an estimate per 1,000 answers for each model (with the default model about four dollars per 1,000 answers). Daily and per-visitor limits keep the bill under control.

= Will he invent prices? =

He is told to use only your pages and the facts you write, and to say so when he does not know. Check his answers on the Conversations screen.

= Does it use cookies? =

No. The chat history of the current visit is kept in the visitor's browser (sessionStorage); a random visitor ID and "hide for today" are kept in localStorage.

== External services ==

Viks sends text to one AI provider, and only after you have connected one. Without a connected provider nothing is sent anywhere. Which service gets the text depends on the connection you choose on **AI & knowledge**:

* **WordPress AI** (the WordPress AI Client, WordPress 7.0+; used by default): the text goes through WordPress to the provider you connected in Settings → Connectors, for example OpenAI, Anthropic or Google. The terms and the privacy policy of that provider apply; its connector plugin names them.
* **ChatGPT (OpenAI)**, with your own key: the OpenAI API (https://api.openai.com). Terms of use: https://openai.com/policies/terms-of-use/ — privacy policy: https://openai.com/policies/privacy-policy/
* **Claude (Anthropic)**, with your own key: the Claude API (https://api.anthropic.com). Commercial terms: https://www.anthropic.com/legal/commercial-terms — privacy policy: https://www.anthropic.com/legal/privacy

What is sent, and when:

* **A visitor writes to the chat:** your server sends the message, the last messages of this chat, the title, address and visible text of the page the visitor is on, the list of pages they opened during the visit, and the knowledge base of your site (page summaries and your business facts).
* **The knowledge base is built or updated** (when you press "Rebuild the knowledge base", a minute after you update a page, and at night for changed pages): your server sends the text of the pages of your site that need a new summary. No visitor data is sent.
* **You open the Viks admin pages or press "Test connection":** your server may ask the provider which models can be used; "Test connection" also sends a one-word test request. No visitor data is sent.

Data of a visitor is sent only after that visitor writes to the chat. The visitor's browser never contacts the provider: every request is made by your server.

With your own key, the address of the API can be changed for a proxy with the filters `viks_am_openai_base` (OpenAI or an OpenAI-compatible API) and `viks_am_anthropic_base` (Claude).

== Privacy ==

* What is sent to the AI provider and when: see "External services" above. Mention it in your privacy policy; the plugin suggests a ready paragraph on **Limits & privacy**.
* Conversations are stored on your server (messages, the page and the scroll position, the browser type) to show them on the Conversations screen. You can turn this off; then only the message counter of each visitor is kept.
* No cookies. For rate limiting the server keeps an anonymous salted hash of the IP address and browser for one hour.
* The plugin has no analytics of its own and sends nothing to the plugin author.

== Screenshots ==

1. A scenario on the Prices page: Viks walks to the main button, points at it and explains the next step (sample site).
2. Overview: status, today's AI answers and the setup checklist (sample data).
3. AI & knowledge: WordPress AI, ChatGPT or Claude, your business facts and the knowledge base.
4. Scenarios: when Viks walks up on his own, what he says and what he points at.

== Changelog ==

= 0.4.1 =
* New: a short list of the other free Vicsor plugins at the bottom of the Overview, and "Other plugins" / "Rate" links on the Plugins screen. It is static (nothing is loaded from the internet) and hidden when the plugin is shown under another name.
* Translations: the plugin name, description and the notice about the old copy are translated into all bundled languages.

= 0.4.0 =
* WordPress AI: on WordPress 7.0+ Viks can answer through the WordPress AI Client. The provider, its key and the model are set once for the whole site in Settings → Connectors. It is the default when no key was saved before; your own ChatGPT or Claude key keeps working as it did.
* Security: the settings printed on the page are JSON-encoded with HTML-sensitive characters escaped; only addresses of this site (checked by host, not by prefix) enter the site map, and the knowledge reader refuses other hosts and redirects that leave the site.
* Deleting the old copy ("Viks — AI Manager") keeps the data without touching its files: Viks sets its own data aside and puts it back.
* New filter for developers: `viks_am_wp_ai_prompt` (the WordPress AI Client prompt builder).

= 0.3.1 =
* Privacy: the chat ID is stored in the browser only after the visitor's first message; AI tips (Pro) never start a conversation on the server, are kept only in a conversation the visitor started, and never send the list of visited pages. The suggested privacy paragraph says so.
* Fixed: messages with a long page title or "reading" block were not saved (a byte cut broke a multi-byte character) while the message counter still grew; now cut by characters, and the counter counts only stored messages.

= 0.3.0 =
* New name: Vicsor Viks — AI Site Guide (formerly "Viks — AI Manager"). Settings, conversations and the knowledge base stay: while the old copy is active, Vicsor Viks waits and asks you to remove it, and deleting the old copy keeps the data.
* Translations come from translate.wordpress.org; the guide answers in the page language when that language's translation is installed.
* Admin screens: every pre-built HTML fragment is escaped with an explicit list of allowed tags.
* No early translation loading on WordPress 6.7+ (the nightly knowledge base schedule is checked on init).
* Tested up to WordPress 7.2.

= 0.2.2 =
* Maintenance release.

= 0.2.1 =
* The knowledge base is written by one run at a time: an atomic database lock now guards the full read, the nightly "changed pages" run, the re-read of a saved page and WP-CLI (a crashed run's lock is taken over after 5 minutes).
* The default "Hide Viks on these paths" list no longer contains the admin path: the admin area never shows Viks anyway.

= 0.2.0 =
* Choose the AI provider: ChatGPT (OpenAI) or Claude (Anthropic). Each keeps its own key and model; "Test connection" tests the provider shown on the screen, a how-to for each key, Claude models with prices, and the key of Rankprobe or Siteprobe on the same site can be reused with one click.
* Every AI request goes through the chosen provider: visitor replies, page summaries of the knowledge base and the connection test. Claude: short thinking (effort "low") for chat replies, the prompt cache for the rules part of the prompt, and a server-side fallback model when a request is declined.
* The suggested privacy paragraph names the company that actually gets the chat (OpenAI or Anthropic).
* Clearer AI error messages (rejected key, no credit, busy provider, declined request).
* For add-ons: `ViksAI\Llm` (post(), url(), headers(), to_claude(), from_claude(), retry_body(), provider()), `Settings::model()`, the filter `viks_am_llm_request` (stream for both providers; `viks_am_openai_request` still fires for OpenAI) and the SSE event "reset" in the chat.

= 0.1.3 =
* "Visitor's language" mode: the first tip and its quick replies are in the language of the page (or the one the visitor chose), not in English; short or ambiguous messages (e.g. the same words in Ukrainian and Russian) get a reply in the chat language.

= 0.1.2 =
* Conversations can be linked to a WordPress account (column user_id, Store::link_user(), Store::sessions_of()); the conversation screen shows the account (filter viks_am_account_url).

= 0.1.1 =
* Delete a conversation (with all its messages) on the Conversations screen, e.g. when a visitor asks for it.
* Deactivating the plugin stops its cron events (knowledge base re-read and nightly update).
* New action viks_am_session_deleted for add-ons.

= 0.1.0 =
* First release: animated guide, AI chat with your OpenAI key, knowledge base from your pages, offline answers, scenarios, contact buttons, conversation log, limits, Polylang support, nightly knowledge base update, translations into 7 languages and hooks for add-ons.

== Upgrade Notice ==

= 0.2.0 =
Claude (Anthropic) can now write the answers instead of ChatGPT. Your OpenAI settings stay as they are.

= 0.1.1 =
Delete conversations from the admin; cron stops on deactivation.

= 0.1.0 =
First release.
