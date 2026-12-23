#!/bin/bash
set -e

VERSIONS=("8.1" "8.2" "8.3" "8.4" "8.5" "8.6")
ARCHS=("gnu" "musl")

mkdir -p output

for version in "${VERSIONS[@]}"; do
    for arch in "${ARCHS[@]}"; do
        # php images for 8.5+ are no longer published for bullseye
        case "$version" in
            8.1|8.2|8.3|8.4) debian=bullseye ;;
            *) debian=bookworm ;;
        esac

        echo "Building for PHP $version ($arch)..."
        
        # Build the image and export the artifact
        # We use --output type=local to extract files from the build
        DOCKER_BUILDKIT=1 docker build \
            --file Dockerfile.$arch \
            --build-arg PHP_VERSION=$version \
            --build-arg DEBIAN_RELEASE=$debian \
            --output type=local,dest=output/$version/$arch \
            .
            
        # Rename for clarity
        mv output/$version/$arch/libext_shopware.so output/shopware-php-${version}-${arch}.so
        rm -rf output/$version
        
        echo "Built output/shopware-php-${version}-${arch}.so"
    done
done

echo "All builds complete. Artifacts are in output/"
