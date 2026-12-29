/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as published
 *  by the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

import {ClipboardPipeline, Plugin} from 'ckeditor5';

export default class SingleLinePlugin extends Plugin {

    static get requires() {
        return [ ClipboardPipeline ];
    }
    init() {
        const editor = this.editor;
        const view = editor.editing.view;
        const viewDocument = view.document;

        //Listen to enter presses
        this.listenTo( viewDocument, 'enter', ( evt, data ) => {
            //If user presses enter, prevent the enter action
            evt.stop();
        }, { priority: 'high' } );

        //And put the content of pastes (and drops) with multiple lines into a single line
        this.listenTo( editor.plugins.get( ClipboardPipeline ), 'contentInsertion', ( evt, data ) => {
            data.content = this._toSingleLine( data.content );
        }, { priority: 'highest' } );
    }

    /**
     * Returns a document fragment with the text of all blocks of the given one, where line breaks are replaced by spaces.
     */
    _toSingleLine( content ) {
        const model = this.editor.model;

        return model.change( writer => {
            const result = writer.createDocumentFragment();
            let needsSpace = false;

            const append = ( parent ) => {
                for ( const child of Array.from( parent.getChildren() ) ) {
                    if ( child.is( '$text' ) ) {
                        if ( needsSpace && !result.isEmpty ) {
                            writer.appendText( ' ', result );
                        }
                        needsSpace = false;
                        writer.appendText( child.data, child.getAttributes(), result );
                    } else if ( child.is( 'element', 'softBreak' ) || !model.schema.isInline( child ) ) {
                        needsSpace = true;
                        append( child );
                        needsSpace = true;
                    } else {
                        writer.append( writer.cloneElement( child ), result );
                    }
                }
            };
            append( content );

            return result;
        } );
    }
}
