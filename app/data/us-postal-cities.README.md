# US ZIP-to-city reference

Bundled offline data, 38,482 distinct ZIP codes. Format: ZIP (five characters), postal state abbreviation, locality, optional nonnegative ZIP-area population (empty when unavailable), tab separated; no header. No runtime downloads or geocoding requests.

Sources (pinned by original Git blob SHA):
- [USPS ZIP Codes by Paul Ellis](https://github.com/pseudosavant/usps-zip-codes), dist/ZIPCodes.json, blob 28308bbb3ff23d0f85c099745704fd0def09cc53. README states MIT license; copyright 2025 Paul Ellis. Based on [USPS ZIP Locale Detail](https://postalpro.usps.com/ZIP_Locale_Detail).
- [Ready APIs curated US ZIPs](https://github.com/ReadyAPIs-com/curated-us-zips), data/us-zips.csv, blob fff8a96dd6e94d7e2a00fdcca19a4d05d5b7e9d9. [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/); upstream sources USPS, US Census Bureau and [SimpleMaps US ZIP Codes Basic](https://simplemaps.com/data/us-zips), also CC BY 4.0.

Transformation: retain ZIP, state, city and population when the curated ZIP/state/city agrees with the merged mapping. Population is grouped by postal locality for a modest geographic ranking hint; it is not municipal population. USPS-derived mapping wins for overlapping codes. Use curated casing when both sources agree case-insensitively. Curated data supplements 513 otherwise absent codes, including 86052 North Rim, AZ. Keep original uppercase spelling where no equivalent curated name exists. Validate unique five-digit ZIPs and two-letter state codes.

Postal locality is not municipal containment or delivery-point verification. A matching ZIP cannot establish that a street address is correct. Unknown or conflicting ZIPs are never guessed from nearest towns.

MIT license notice for the Paul Ellis source:

Copyright (c) 2025 Paul Ellis

Permission is hereby granted, free of charge, to any person obtaining a copy of this software and associated documentation files (the "Software"), to deal in the Software without restriction, including without limitation the rights to use, copy, modify, merge, publish, distribute, sublicense, and/or sell copies of the Software, and to permit persons to whom the Software is furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.
