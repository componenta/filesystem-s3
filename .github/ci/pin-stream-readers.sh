#!/usr/bin/env bash
set -euo pipefail

branch='refactor/shared-stream-read-operations'
if [[ "${GITHUB_REF:-}" != "refs/heads/$branch" && "${GITHUB_HEAD_REF:-}" != "$branch" ]]; then
    exit 0
fi

readonly resource_reader_sha='cbc194e1835ebbd27543b27f6b665396fa636bae'
readonly stream_reader_sha='5fca17cd8b762a03548014ca6975983b2e2d3211'

configure_reader() {
    local package=$1 sha=$2 version=$3 repository

    curl --fail --silent --show-error --location --retry 3 \
        "https://raw.githubusercontent.com/componenta/$package/$sha/composer.json" \
        --output "$manifest"
    repository="$(php -r '
        [$file, $name, $sha, $version] = array_slice($argv, 1);
        $package = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        if (($package["name"] ?? null) !== "componenta/" . $name) {
            throw new RuntimeException("Unexpected reader manifest.");
        }
        $package["version"] = $version;
        $package["dist"] = [
            "type" => "zip",
            "url" => "https://api.github.com/repos/componenta/$name/zipball/$sha",
            "reference" => $sha,
        ];
        echo json_encode(["type" => "package", "package" => $package], JSON_THROW_ON_ERROR);
    ' "$manifest" "$package" "$sha" "$version")"
    composer config --json "repositories.$package-verification" "$repository"
}

case "${1:-}" in
    configure)
        manifest="$(mktemp)"
        trap 'rm -f -- "$manifest"' EXIT
        configure_reader resource-stream-reader "$resource_reader_sha" 2.0.0
        configure_reader stream-reader "$stream_reader_sha" 1.2.0
        ;;
    verify)
        php -r '
            require "vendor/autoload.php";
            $lock = json_decode(file_get_contents("composer.lock"), true, flags: JSON_THROW_ON_ERROR);
            $packages = array_column($lock["packages"], null, "name");
            $expected = [
                "componenta/resource-stream-reader" => $argv[1],
                "componenta/stream-reader" => $argv[2],
            ];
            foreach ($expected as $name => $sha) {
                $dist = $packages[$name]["dist"] ?? [];
                if (($dist["type"] ?? null) !== "zip" || ($dist["reference"] ?? null) !== $sha
                    || ($dist["url"] ?? null) !== "https://api.github.com/repos/$name/zipball/$sha"
                    || Composer\InstalledVersions::getReference($name) !== $sha) {
                    throw new RuntimeException("Unexpected source for $name.");
                }
                echo "Verified $name $sha", PHP_EOL;
            }
        ' "$resource_reader_sha" "$stream_reader_sha"
        ;;
    *)
        printf '%s\n' 'Usage: pin-stream-readers.sh configure|verify' >&2
        exit 2
        ;;
esac
