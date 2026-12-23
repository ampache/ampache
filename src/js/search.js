$.widget( "custom.catcomplete", $.ui.autocomplete, {
    _renderItem: function( ul, item ) {
        // the values are stored names, so each one goes in as text or as an attribute, never as markup
        var link = $( "<a>" );
        if (item.link !== '') {
            link.attr("href", item.link);
        }
        if (item.image !== '') {
            $( "<img class='searchart' alt=''>" ).attr("src", item.image).appendTo( link );
        }
        $( "<span class='searchitemtxt'>" )
            .text(item.label + (item.album ? " - " + item.album : "") + ((item.rels === '') ? "" : " - " + item.rels))
            .appendTo( link );

        return $( "<li class='ui-menu-item'>" )
            .data("ui-autocomplete-item", item)
            .append( link )
            .appendTo( ul );
    },
    _renderMenu: function( ul, items ) {
        var that = this, currentType = "";
        $.each( items, function( index, item ) {
            if (item.type !== currentType) {
                $( "<li class='ui-autocomplete-category'>")
                    .data("ui-autocomplete-item", item)
                    .text( item.type )
                    .appendTo( ul );

                currentType = item.type;
            }
            that._renderItem( ul, item );
        });
    }
});

$(function() {
    var minSearchChars = 2;
    $( "#searchString" )
        // don't navigate away from the field on tab when selecting an item
        .bind( "keydown", function( event ) {
            if ( event.keyCode === $.ui.keyCode.TAB && $( this ).data( "custom-catcomplete" ).widget().is(":visible") ) {
                event.preventDefault();
            }
        })
        // reopen previous search results
        .bind( "click", function( event ) {
            if ($( this ).val().length >= minSearchChars) {
                $( this ).data( "custom-catcomplete" ).search();
            }
        })
        .catcomplete({
            source: function( request, response ) {
                $.getJSON( jsAjaxUrl, {
                    page: 'search',
                    action: 'search',
                    target: $('#searchStringRule').val(),
                    search: request.term,
                    xoutput: 'json'
                }, response );
            },
            search: function() {
                // custom minLength
                if ($( this ).val().length < minSearchChars) {
                    return false;
                }
            },
            focus: function() {
                // prevent value inserted on focus
                return false;
            },
            select: function( event, ui ) {
                if (event.keyCode === $.ui.keyCode.ENTER) {
                    NavigateTo(ui.item.link);
                }

                return false;
            }
        });
    // the page changes without a reload: left open, the suggestions would hide a phone's whole results page;
    // the blur also cancels a lookup still on its way, and puts the phone's keyboard away
    $( "#searchString" ).closest( "form" ).on( "submit", function() {
        $( "#searchString" ).trigger( "blur" ).catcomplete( "close" );
    });
});