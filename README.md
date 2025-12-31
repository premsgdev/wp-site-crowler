# Website Health & Broken Link Checker

This tool checks websites (especially WordPress sites) and creates a clear report about their health.

---

## What this tool checks

For each website, the tool will:

- Check if the site is **online or broken**
- Detect whether the site is **built with WordPress**
- Identify if the **WordPress version is outdated**
- Find **broken links** inside the website menu and pages
- Detect common WordPress problems such as:
  - White Screen of Death (blank page)
  - Database connection errors
  - Site stuck in maintenance mode
  - Missing styles or images
  - Visible PHP error messages
  - Suspicious large number of pages (possible hacking)

It also checks **publicly visible WordPress plugins** and warns if any plugin appears outdated.

---

## What you need

- Docker installed on your computer  
  (Docker Desktop works on Windows, macOS, and Linux)

  https://docs.docker.com/engine/install/

Nothing else is required.

---

## How to use

### 1. Add your websites
Open the file `urls.json` and add the websites you want to check.

Example:
```json
{
  "urls": [
    "https://example.com",
    "https://your-website.com"
  ]
}
```
### 2. Run the tool

In the project folder, run:

```bash
docker compose up --build
```

### 3. View the report

After the scan finishes, reports will appear in the reports/ folder.3. Each website gets its own report file,

## Updating plugin version rules

The file plugin-baseline.json controls which plugin versions are considered outdated.

You can edit this file at any time without changing the code.