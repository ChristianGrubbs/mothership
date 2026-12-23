# Library benchmark

Use the same account, assets, page size and network for both builds. Keep the
Library unchanged during the comparison. Record the build commit, sample count,
median and interquartile range. Run these two workloads separately. Match each
window to the [nginx route timings](linux-host.md#operating) by UTC time and
request count. Keep signed links, credentials and response bodies out of reports.

## First image preview

1. Sign in and open All assets with 250 items. Choose a regular still image
   and note its dimensions. Scroll its tile into view and let thumbnails settle.
2. Record the first click in the browser performance panel. Measure from click
   to the first frame showing the current full image after decode. Separately
   record the show request duration, image request start relative to the click
   and image transfer duration. A visible spinner is not a decoded image.
3. Repeat in ten fresh tabs after a warmup. Keep cached and network transfers
   separate. Record the first cold visit separately from repeat visits.
4. Confirm the arrows match the visible order at both page edges and in the
   middle. A preview opened without a known result order must retain server
   navigation. Check that a hidden asset still answers 404.

## Unfiltered CLI page

Use a configured `mothership` CLI with at least 250 visible assets. This times
fresh processes including startup, authentication, transfer and output. One
warmup and twelve measured reads must all return the same ordered page.

```python
import hashlib, json, statistics, subprocess, time

times = []
for i in range(13):
    start = time.perf_counter()
    raw = subprocess.check_output(["mothership", "ls", "--limit", "250"], timeout=15)
    ms = (time.perf_counter() - start) * 1000
    data = json.loads(raw)
    if len(data["data"]) != 250:
        raise ValueError("Expected a full page")
    digest = hashlib.sha256(json.dumps(data, sort_keys=True).encode()).hexdigest()
    if i == 0:
        baseline = digest
    elif digest != baseline:
        raise ValueError("Page changed during the run")
    else:
        times.append(ms)
q1, median, q3 = statistics.quantiles(times, n=4, method="inclusive")
print(f"median {median:.1f} ms, IQR width {q3-q1:.1f} ms, digest {baseline}")
```

Compare the digest across builds. If it changes, inspect the source data,
permissions and ordering before attributing a latency change to the code.
For PostgreSQL, compare the count and ordered page plans on the same read-only
snapshot. Check both standalone files and grouped captures with live and
trashed primary files.
