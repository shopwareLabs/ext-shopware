//! Names, parameters and safety of the filters, functions and tests of Twig.

use syntax::ast::Strategy;

macro_rules! builtins {
    ($(#[$doc:meta])* $kind:ident { $($variant:ident = $name:literal ($($param:literal),*);)* }) => {
        $(#[$doc])*
        #[derive(Debug, Clone, Copy, PartialEq, Eq)]
        #[allow(clippy::enum_variant_names, reason = "Twig has a filter named `filter`")]
        pub enum $kind { $($variant),* }

        impl $kind {
            pub fn find(name: &[u8]) -> Option<Self> {
                $(if name == $name.as_bytes() { return Some(Self::$variant); })*
                None
            }

            pub fn name(self) -> &'static str {
                match self { $(Self::$variant => $name),* }
            }

            /// All names, in the order of Twig.
            pub const NAMES: &'static [&'static str] = &[$($name),*];

            /// The parameters in PHP. `?` marks an optional one, and a trailing
            /// `...` takes any number of values.
            pub fn params(self) -> &'static [&'static str] {
                match self { $(Self::$variant => &[$($param),*]),* }
            }
        }
    };
}

builtins! {
    /// The parameters leave out the filtered value.
    Filter {
        Date = "date"("?format", "?timezone");
        DateModify = "date_modify"("modifier");
        Format = "format"("values...");
        Replace = "replace"("from");
        NumberFormat = "number_format"("?decimal", "?decimalPoint", "?thousandSep");
        Abs = "abs"();
        Round = "round"("?precision", "?method");
        UrlEncode = "url_encode"();
        JsonEncode = "json_encode"("?flags", "?depth");
        ConvertEncoding = "convert_encoding"("to", "from");
        Title = "title"();
        Capitalize = "capitalize"();
        Upper = "upper"();
        Lower = "lower"();
        StripTags = "striptags"("?allowable_tags");
        Trim = "trim"("?characterMask", "?side");
        Nl2br = "nl2br"();
        Spaceless = "spaceless"();
        Join = "join"("?glue", "?and");
        Split = "split"("delimiter", "?limit");
        Sort = "sort"("?arrow");
        Merge = "merge"("...");
        Batch = "batch"("size", "?fill", "?preserveKeys");
        Column = "column"("name", "?index");
        Filter = "filter"("arrow");
        Map = "map"("arrow");
        Reduce = "reduce"("arrow", "?initial");
        Find = "find"("arrow");
        Reverse = "reverse"("?preserveKeys");
        Shuffle = "shuffle"();
        Length = "length"();
        Slice = "slice"("start", "?length", "?preserveKeys");
        First = "first"();
        Last = "last"();
        Default = "default"("?default");
        Keys = "keys"();
        Invoke = "invoke"("arguments...");
        Escape = "escape"("?strategy", "?charset", "?autoescape");
        E = "e"("?strategy", "?charset", "?autoescape");
        Raw = "raw"();
        IntVal = "intval"();
        FloatVal = "floatval"();
        StrVal = "strval"();
        BoolVal = "boolval"();
        Md5 = "md5"();
        Sha256 = "sha256"();
    }
}

builtins! {
    Function {
        Parent = "parent"();
        Block = "block"("name", "?template");
        Attribute = "attribute"("variable", "attribute", "?arguments");
        Max = "max"("value", "values...");
        Min = "min"("value", "values...");
        Range = "range"("low", "high", "?step");
        Constant = "constant"("constant", "?object", "?checkDefined");
        Cycle = "cycle"("values", "position");
        Random = "random"("?values", "?max");
        Date = "date"("?date", "?timezone");
        Include = "include"("template", "?variables", "?withContext", "?ignoreMissing", "?sandboxed");
        IncludeOnly = "include_only"("template", "?variables", "?ignoreMissing");
        Source = "source"("name", "?ignoreMissing");
        EnumCases = "enum_cases"("enum");
        Enum = "enum"("enum");
        SwBlock = "sw_block"("name", "?template");
        SwInclude = "sw_include"("template", "?variables", "?withContext", "?ignoreMissing");
        VersionCompare = "version_compare"("version1", "version2", "?operator");
    }
}

builtins! {
    Test {
        Even = "even"();
        Odd = "odd"();
        Defined = "defined"();
        SameAs = "same as"("other");
        None = "none"();
        Null = "null"();
        DivisibleBy = "divisible by"("by");
        Constant = "constant"("constant", "?object");
        Empty = "empty"();
        Iterable = "iterable"();
        Sequence = "sequence"();
        Mapping = "mapping"();
        True = "true"();
        False = "false"();
        Array = "array"();
        Bool = "bool"();
        Boolean = "boolean"();
        Callable = "callable"();
        Float = "float"();
        Int = "int"();
        Integer = "integer"();
        Object = "object"();
        Scalar = "scalar"();
        String = "string"();
    }
}

/// The set of strategies a value is already safe for.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Default)]
pub struct Safe {
    builtin: u8,
    /// Only one, because more are never needed at once.
    custom: Option<&'static str>,
}

impl Safe {
    pub const NONE: Self = Self {
        builtin: 0,
        custom: None,
    };
    pub const ALL: Self = Self {
        builtin: 0xFF,
        custom: None,
    };

    pub fn is_none(self) -> bool {
        self.builtin == 0 && self.custom.is_none()
    }

    pub fn of(strategy: Strategy) -> Self {
        let bit = match strategy {
            Strategy::Html => 0,
            Strategy::Js => 1,
            Strategy::Css => 2,
            Strategy::Url => 3,
            Strategy::HtmlAttr => 4,
            Strategy::HtmlAttrRelaxed => 5,
            Strategy::Custom(name) => {
                return Self {
                    builtin: 0,
                    custom: Some(name),
                };
            }
        };
        Self {
            builtin: 1 << bit,
            custom: None,
        }
    }

    pub fn from_name(name: &[u8]) -> Self {
        if name == b"all" {
            return Self::ALL;
        }
        // Attribute escaping also covers what the weaker strategies escape.
        match Strategy::named(name) {
            Strategy::HtmlAttr => Self::of(Strategy::HtmlAttr)
                .or(Self::of(Strategy::HtmlAttrRelaxed))
                .or(Self::of(Strategy::Html)),
            Strategy::HtmlAttrRelaxed => {
                Self::of(Strategy::HtmlAttrRelaxed).or(Self::of(Strategy::Html))
            }
            strategy => Self::of(strategy),
        }
    }

    pub fn and(self, other: Self) -> Self {
        let both = |a: Self, b: Self| a.custom.filter(|name| b.has(Strategy::Custom(name)));
        Self {
            builtin: self.builtin & other.builtin,
            custom: both(self, other).or(both(other, self)),
        }
    }

    pub fn or(self, other: Self) -> Self {
        Self {
            builtin: self.builtin | other.builtin,
            custom: self.custom.or(other.custom),
        }
    }

    pub fn has(self, strategy: Strategy) -> bool {
        if self.builtin == Self::ALL.builtin {
            return true;
        }
        match strategy {
            Strategy::Custom(name) => self.custom == Some(name),
            strategy => self.builtin & Self::of(strategy).builtin != 0,
        }
    }
}
