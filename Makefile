UNAME_S := $(shell uname -s)

# Cargo features to build, for example "make build FEATURES=twig"
FEATURES ?=
CARGO_FEATURES = $(if $(FEATURES),--features "$(FEATURES)")

# Tests of the features that are built
SUITES = extension$(if $(filter twig,$(FEATURES)),$(COMMA)twig)
COMMA := ,

build:
ifeq ($(UNAME_S),Darwin)
	export PKG_CONFIG_PATH="/opt/homebrew/lib/pkgconfig:$(PKG_CONFIG_PATH)" && \
	export LIBRARY_PATH="/opt/homebrew/lib:$(LIBRARY_PATH)" && \
	cargo build --release $(CARGO_FEATURES) && \
	cp target/release/libext_shopware.dylib target/release/libext_shopware.so
else
	cargo build --release $(CARGO_FEATURES)
endif

build-debug:
ifeq ($(UNAME_S),Darwin)
	export PKG_CONFIG_PATH="/opt/homebrew/lib/pkgconfig:$(PKG_CONFIG_PATH)" && \
	export LIBRARY_PATH="/opt/homebrew/lib:$(LIBRARY_PATH)" && \
	cargo build $(CARGO_FEATURES) && \
	cp target/debug/libext_shopware.dylib target/debug/libext_shopware.so
else
	cargo build $(CARGO_FEATURES)
endif

test: build
	SHOPWARE_EXTENSION=$(CURDIR)/target/release/libext_shopware.so php -dextension=target/release/libext_shopware.so vendor/bin/phpunit --testsuite $(SUITES)

test-debug: build-debug
	SHOPWARE_EXTENSION=$(CURDIR)/target/debug/libext_shopware.so php -dextension=target/debug/libext_shopware.so vendor/bin/phpunit --testsuite $(SUITES)
