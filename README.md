# Link Bench

Local link checker for WordPress posts, pages, and menus. A 403 stays inconclusive. You replace one URL at a time.

This plugin is not on wordpress.org. Installed copies check `https://www.technologist.services/link-bench-update/link-bench.json` and install a newer zip on their own.

## Publish a new build

Bump `Version` in `link-bench/link-bench.php`, then:

```bash
scripts/publish-link-bench-update.sh
```

That writes `link-bench.zip` and `link-bench.json` to `/var/www/html/link-bench-update/` on the technologist host. The zip contains a `link-bench/` folder. WordPress will not install a GitHub source archive, because that archive is wrapped in the repository name.

The code repository is https://github.com/hesseltined/LinkBenchPlugin
