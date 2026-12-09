"""Exporters: one module per format, registered here. See lexexport.py for the API."""
from .fmt_lexjsonl import LexJsonl
from .fmt_ontolex import Ontolex
from .fmt_rdf import Rdf
from .fmt_skos import Skos
from .fmt_teilex0 import TeiLex0
from .fmt_xdxf import Xdxf

FORMATS = {f.id: f for f in (LexJsonl(), Skos(), Ontolex(), Xdxf(), TeiLex0(), Rdf())}
