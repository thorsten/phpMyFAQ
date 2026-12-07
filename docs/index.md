# phpMyFAQ Manual

phpMyFAQ is a comprehensive, multilingual FAQ system that is entirely database-driven.
It is compatible with a variety of databases for data storage and requires PHP 8.5 or later.
The system features a multi-language Content Management System equipped with a WYSIWYG editor and an Image Manager.
It also provides optional real-time search capabilities with Elasticsearch or OpenSearch.

phpMyFAQ supports flexible multi-user functionality, offering user and group-based permissions on categories and FAQs.
It includes a wiki-like revision feature, a news system, and privacy-friendly visit statistics without visitor tracking.
Administrators can monitor user activities through detailed log files.
Additionally, phpMyFAQ supports adding its own custom pages to the FAQ system.
With support for over 40 languages, it also boasts enhanced automatic content negotiation and HTML5- / CSS3-based
responsive templates.
These Twig-based templates allow for the inclusion of your own text and HTML snippets. There's also a built-in plugin
system for further customization.

Additional features include PDF support, a backup system, a dynamic sitemap, related FAQs, tagging, a glossary,
bookmarks, Web Push notifications, and built-in spam protection systems.
phpMyFAQ also supports two-factor authentication (2FA) and passkeys (WebAuthn) for enhanced security.
An AI-assisted translation feature helps translate content into multiple languages using Google Cloud Translation, DeepL,
Azure Translator, Amazon Translate, or LibreTranslate.
A REST API is available for integration with other systems.
For authentication, phpMyFAQ supports LDAP (e.g. OpenLDAP and Microsoft Active Directory), Microsoft Entra ID,
Keycloak, and generic OpenID Connect providers such as Authentik.
An MCP Server for AI agents is available as well.
The system is easy to install, thanks to its user-friendly installation script.

phpMyFAQ is versatile
and can be run on almost any web hosting provider or deployed in the cloud using the official Docker images.

This documentation serves as a guide to help you install, update, use, and administer phpMyFAQ effectively.

### Copyright

phpMyFAQ is published under the [Mozilla Public License Version 2.0](https://www.mozilla.org/MPL/2.0/) (MPL).
This license guarantees you the free usage of phpMyFAQ, access to the source code, and the right to modify and distribute
phpMyFAQ.

The only restrictions apply to the copyright, which remains at all times at Thorsten Rinne and the phpMyFAQ Team. Any
modified versions of phpMyFAQ will also fall under the terms of MPL. Any other program that may only be accessing
certain functions of phpMyFAQ is not affected by these restrictions and may be distributed under any type of license.

A commercial usage or commercial distribution of phpMyFAQ is allowed, as long as the conditions mentioned above are
met.

We decided to use MPL as the licensing model for phpMyFAQ. We feel that it is a good compromise between the
protection of the openness and free distribution on the one hand and the interaction with other software regardless of
its licensing model. When compared to other licensing models, its text is short and easily comprehensible, even for
newcomers.

This documentation is licensed under a [Creative Commons License](https://creativecommons.org/licenses/by/2.0/).

### Support

If you should run into any problems using phpMyFAQ, check out our support forums at
[forum.phpmyfaq.de](https://forum.phpmyfaq.de/).
You can also use our Bluesky account [@phpmyfaq.de](https://bsky.app/profile/phpmyfaq.de) to ask us short questions.
Additionally, you can find us on [Discord](https://discord.gg/MXX7rRte).
There is no free support by phone or email, please refrain from calling or mailing us.

The phpMyFAQ team offers the following paid services:

- Customizing
- Support

If you're interested, just take a look at our [support page](https://www.phpmyfaq.de/support).
