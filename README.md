# WP Career Suggest

A WordPress plugin that provides **location autocomplete suggestions** (cities & regions in Greece) for job/career sites.  
It builds a **fast prefix + fuzzy search index** from JSON data and integrates via REST API and admin tools.

## Features

- ⚡ Autocomplete for **Greek cities & regions**.
- 🔎 **Prefix search** (fast, up to 3-char indexing).
- 🧠 **Fuzzy matching with Levenshtein distance**.
- 🌍 Supports both **Greek characters** and **Latin transliterations**.
- 📦 Cached index via **WordPress transients** for performance.
- 🛠️ Admin panel button to **regenerate the JSON index** from Jobsearch tables.
- 🔐 Secure REST API with nonce support.
